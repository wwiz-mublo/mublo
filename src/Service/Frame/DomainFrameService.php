<?php
declare(strict_types=1);

namespace Mublo\Service\Frame;

use Mublo\Contract\Frame\DomainFrameEditorInterface;
use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Contract\Site\SiteMutationFingerprint;
use Mublo\Contract\Site\SiteMutationRecorderInterface;
use Mublo\Core\Result\Result;
use Mublo\Repository\Domain\DomainRepository;
use Mublo\Repository\Frame\DomainFrameOverrideRepository;
use Mublo\Service\Domain\DomainResolver;
use Mublo\Core\Rendering\ThemeSkinPolicy;

/**
 * 도메인 프레임 편집 서비스
 *
 * header/footer 오버라이드의 초안 저장 → 게시 → 스킨으로 되돌리기 흐름과
 * theme_config `frame_edit.parts` 플래그를 관리한다.
 *
 * 조회 비용 0 원칙 (계획문서 §4):
 * 게시/되돌리기 시점에만 theme_config 플래그를 갱신하고 도메인 캐시를
 * 무효화한다. 프론트 렌더는 캐시된 플래그만 보고, 플래그가 없는 도메인은
 * 오버라이드 쿼리를 아예 하지 않는다.
 *
 * 마커 처리 (계획문서 §3.2):
 * MUBLO_CSS/MUBLO_JS 마커는 Head/Foot 소유라 편집 대상이 아니다.
 * 운영자 HTML에 마커 문자열이 들어오면 flushWithAssets()가 에셋을 중복
 * 주입하므로 저장 시 제거한다.
 */
class DomainFrameService implements DomainFrameEditorInterface
{
    public const PARTS = ['header', 'footer'];

    /**
     * theme_config 내 프레임 편집 버킷 키
     */
    public const BUCKET = 'frame_edit';

    /**
     * 직접 입력(수동 편집) 크기 상한 — 실수로 수 MB를 붙여 넣으면 모든
     * 프런트 응답에 실리므로 필드별로 제한한다 (mb 문자 수 기준)
     */
    public const MAX_HTML_CHARS = 300_000;
    public const MAX_CSS_CHARS = 150_000;
    public const MAX_JS_CHARS = 150_000;

    public function __construct(
        private DomainFrameOverrideRepository $overrides,
        private DomainRepository $domainRepository,
        private DomainResolver $domainResolver,
        private \Mublo\Infrastructure\Database\Database $db,
        private ?SiteMutationRecorderInterface $mutationRecorder = null,
    ) {
    }

    /**
     * 게시·되돌리기는 프런트에 보이는 헤더·푸터와 theme_config 플래그를 바꾼다.
     * 같은 트랜잭션에서 `frame:<part>`(게시본)와 바뀐 경우 `config:theme` revision을 올린다.
     *
     * 실제로 바뀐 자원만 기록한다(같은 지문이어도 revision이 오르므로 바뀌지 않은 게시본은 건너뛴다).
     *
     * @param array<string, mixed>|null $before 바꾸기 전 게시본
     * @param array<string, mixed>|null $themeConfig 플래그를 바꿨으면 저장한 theme_config 전체
     */
    private function recordMutation(int $domainId, string $part, ?array $before, ?array $themeConfig, ?SiteMutationContext $shared = null): void
    {
        if ($shared === null && $this->mutationRecorder === null) {
            return;
        }
        $context = $shared ?? \Mublo\Contract\Site\SiteMutationScope::context($domainId);
        $after = $this->overrides->findPublished($domainId, $part);
        $fingerprint = static fn(?array $row): string => self::fingerprint($part, $row);
        if ($fingerprint($before) !== $fingerprint($after)) {
            $context->changed('frame:' . $part, 'frame', $fingerprint($after));
        }
        if ($themeConfig !== null) {
            // DomainSettingsService와 같은 지문 규칙(저장한 theme_config 전체)
            $context->changed('config:theme', 'config', SiteMutationFingerprint::hash($themeConfig));
        }
        // 공유 문맥(사이트 편집 변경 묶음)이면 자원만 모으고, 기록은 최상위 호출자가 한 번 한다.
        if ($shared === null && !$context->isEmpty()) {
            $this->mutationRecorder?->record($context);
        }
    }

    /**
     * 편집 상태 조회 (에디터용 — draft 포함 전체 행)
     */
    public function get(int $domainId, string $part): ?array
    {
        $this->assertPart($part);

        return $this->overrides->find($domainId, $part);
    }

    public function hasDraft(int $domainId, string $part): bool
    {
        return $this->get($domainId, $part) !== null;
    }

    /**
     * 초안 저장 — 게시본·프론트에는 영향 없음
     */
    public function saveDraft(
        int $domainId,
        string $part,
        string $html,
        string $css = '',
        string $js = '',
        ?string $seededFromSkin = null,
        ?int $updatedBy = null
    ): Result {
        $this->assertPart($part);

        if ($tooLarge = self::sizeError($html, $css, $js)) {
            return Result::failure($tooLarge);
        }

        $this->overrides->saveDraft(
            $domainId,
            $part,
            self::stripAssetMarkers($html),
            $css,
            $js,
            $seededFromSkin,
            $updatedBy
        );

        return Result::success('초안이 저장되었습니다.');
    }

    /**
     * 게시 — draft를 게시본으로 승격하고 프론트 렌더 플래그를 켠다
     */
    public function publish(int $domainId, string $part, ?int $updatedBy = null): Result
    {
        $this->assertPart($part);

        // 행 상태 전환과 렌더 플래그는 한 트랜잭션 — 하나만 성공한 불일치
        // 상태(행은 published인데 플래그는 꺼짐)를 만들지 않는다.
        // 캐시 무효화는 커밋이 확정된 뒤에만 수행한다.
        try {
            $published = $this->db->transaction(function () use ($domainId, $part, $updatedBy): bool {
                $before = $this->overrides->findPublished($domainId, $part);
                if (!$this->overrides->publish($domainId, $part, $updatedBy)) {
                    return false;
                }
                $themeConfig = $this->updateFlag($domainId, $part, true);
                $this->recordMutation($domainId, $part, $before, $themeConfig);
                return true;
            });
        } catch (\Throwable $e) {
            error_log("[DomainFrameService] publish failed ({$domainId}/{$part}): " . $e->getMessage());
            return Result::failure('게시 처리에 실패했습니다. 변경 사항은 적용되지 않았습니다.');
        }

        if (!$published) {
            return Result::failure('게시할 초안이 없습니다.');
        }

        return Result::success('게시되었습니다. 이제 파일 스킨 대신 이 내용이 렌더됩니다.');
    }

    /**
     * 스킨으로 되돌리기 — 비파괴 (명확한 탈출구, §3.7)
     *
     * 게시만 해제하고(status→draft) 편집 내용은 초안으로 보관한다.
     * 프론트는 즉시 파일 스킨으로 복귀하며, 초안은 언제든 재게시할 수 있다.
     * 물리 삭제는 하지 않는다 — "새로 시작"은 에디터에서 시드를 다시 불러
     * 저장하는 것으로 충분하다.
     */
    public function revertToSkin(int $domainId, string $part, ?SiteMutationContext $mutation = null): Result
    {
        $this->assertPart($part);

        try {
            $this->db->transaction(function () use ($domainId, $part, $mutation): bool {
                $before = $this->overrides->findPublished($domainId, $part);
                $this->overrides->unpublish($domainId, $part);
                $themeConfig = $this->updateFlag($domainId, $part, false);
                $this->recordMutation($domainId, $part, $before, $themeConfig, $mutation);
                return true;
            });
        } catch (\Throwable $e) {
            error_log("[DomainFrameService] revert failed ({$domainId}/{$part}): " . $e->getMessage());
            return Result::failure('되돌리기 처리에 실패했습니다. 변경 사항은 적용되지 않았습니다.');
        }

        return Result::success('파일 스킨으로 되돌렸습니다. 편집 내용은 초안으로 보관되어 언제든 다시 게시할 수 있습니다.');
    }

    /**
     * 새 HTML·CSS 로 바꾸고 바로 게시한다 — 사이트 편집 도구(frame.update)용
     *
     * 초안도 같은 내용이 된다(편집기에서 "저장 후 게시"한 것과 같다). 게시본의 JS 는 그대로 둔다
     * (이 경로는 스크립트를 만들지 않는다). 게시되지 않은 상태였으면 JS 는 비운다.
     * $mutation 을 주면 그 문맥에 자원만 모으고 기록은 호출자가 한다.
     */
    public function replacePublished(
        int $domainId,
        string $part,
        string $html,
        string $css,
        ?int $updatedBy = null,
        ?SiteMutationContext $mutation = null
    ): Result {
        $this->assertPart($part);
        $html = self::stripAssetMarkers($html);
        if ($tooLarge = self::sizeError($html, $css, '')) {
            return Result::failure($tooLarge);
        }

        try {
            $this->db->transaction(function () use ($domainId, $part, $html, $css, $updatedBy, $mutation): void {
                $before = $this->overrides->findPublished($domainId, $part);
                $js = (string) ($before['js'] ?? '');
                $this->overrides->replacePublished($domainId, $part, $html, $css, $js, $updatedBy);
                $themeConfig = $this->updateFlag($domainId, $part, true);
                $this->recordMutation($domainId, $part, $before, $themeConfig, $mutation);
            });
        } catch (\Throwable $e) {
            error_log("[DomainFrameService] replace failed ({$domainId}/{$part}): " . $e->getMessage());
            return Result::failure('게시 처리에 실패했습니다. 변경 사항은 적용되지 않았습니다.');
        }

        return Result::success('게시되었습니다.');
    }

    /**
     * 행을 기록해 둔 상태로 되돌린다 — 사이트 편집 되돌리기용
     *
     * 게시 플래그도 행의 상태(published 여부)에 맞춘다. null 이면 행을 지우고 파일 스킨으로 돌아간다.
     *
     * @param array{status:string,html:?string,css:?string,js:?string,draft_html:?string,draft_css:?string,draft_js:?string,seeded_from_skin:?string,updated_by:?int}|null $row
     */
    public function restoreRow(int $domainId, string $part, ?array $row, ?SiteMutationContext $mutation = null): Result
    {
        $this->assertPart($part);

        try {
            $this->db->transaction(function () use ($domainId, $part, $row, $mutation): void {
                $before = $this->overrides->findPublished($domainId, $part);
                $this->overrides->restoreRow($domainId, $part, $row);
                $themeConfig = $this->updateFlag($domainId, $part, ($row['status'] ?? null) === 'published');
                $this->recordMutation($domainId, $part, $before, $themeConfig, $mutation);
            });
        } catch (\Throwable $e) {
            error_log("[DomainFrameService] restore failed ({$domainId}/{$part}): " . $e->getMessage());
            return Result::failure('헤더·푸터를 되돌리지 못했습니다.');
        }

        return Result::success('되돌렸습니다.');
    }

    /**
     * 게시본 지문 — `frame:<part>` 변경 기록과 같은 규칙
     *
     * @param array<string, mixed>|null $published findPublished() 행 (게시되지 않았으면 null)
     */
    public static function fingerprint(string $part, ?array $published): string
    {
        return SiteMutationFingerprint::hash($published ?? ['published' => false, 'part' => $part]);
    }

    private static function sizeError(string $html, string $css, string $js): ?string
    {
        foreach ([
            ['HTML', $html, self::MAX_HTML_CHARS],
            ['CSS', $css, self::MAX_CSS_CHARS],
            ['JS', $js, self::MAX_JS_CHARS],
        ] as [$label, $value, $max]) {
            if (mb_strlen($value) > $max) {
                return sprintf(
                    '%s가 허용 크기(%s자)를 초과했습니다. 큰 이미지는 파일로 업로드하고 경로만 참조하세요.',
                    $label,
                    number_format($max)
                );
            }
        }
        return null;
    }

    /**
     * 편집 시드 로드 (§3.6 — 빈 캔버스 금지)
     *
     * 1순위: 현재 사용 중인 프레임 스킨의 {Part}.seed.html
     * 폴백: 코어 basic 스킨 공식 시드 (이때 skin 값으로 폴백 여부를 알 수 있어
     *        에디터가 "이 스킨은 시드를 제공하지 않습니다" 안내를 띄운다)
     *
     * @return array{html: string, skin: string} skin = 시드를 제공한 스킨 ('' = 시드 없음)
     */
    public static function loadSeed(string $frameSkin, string $part): array
    {
        if (!in_array($part, self::PARTS, true)) {
            error_log("[DomainFrameService] Invalid seed part rejected: {$part}");
            return ['html' => '', 'skin' => ''];
        }

        $frameSkin = ThemeSkinPolicy::resolveExisting('frame', $frameSkin);
        $file = ucfirst($part) . '.seed.html';

        foreach (array_unique([$frameSkin, 'basic']) as $skin) {
            $path = MUBLO_VIEW_PATH . "/Front/frame/{$skin}/{$file}";
            if (is_file($path)) {
                return ['html' => (string) file_get_contents($path), 'skin' => $skin];
            }
        }

        return ['html' => '', 'skin' => ''];
    }

    /**
     * theme_config에서 게시된 파트 목록 읽기 (프론트 렌더의 플래그 확인용)
     *
     * @return string[] 예: ['header'] — 게시된 오버라이드가 있는 파트만
     */
    public static function publishedParts(array $themeConfig): array
    {
        $parts = $themeConfig[self::BUCKET]['parts'] ?? [];
        if (!is_array($parts)) {
            return [];
        }

        return array_values(array_intersect($parts, self::PARTS));
    }

    public function getPublishedParts(array $themeConfig): array
    {
        return self::publishedParts($themeConfig);
    }

    /**
     * MUBLO_CSS / MUBLO_JS 마커 주석 제거 (§3.2 — 중복 주입 방지)
     */
    public static function stripAssetMarkers(string $html): string
    {
        return (string) preg_replace('/<!--\s*MUBLO_(?:CSS|JS)[^>]*-->/u', '', $html);
    }

    /**
     * theme_config `frame_edit.parts` 플래그 갱신
     *
     * 확장 소유 버킷 보존 원칙에 따라 frame_edit 버킷만 갈아끼운다.
     * 트랜잭션 안에서 호출된다 — 저장 실패는 예외로 승격해 전체를 롤백시킨다.
     *
     * 도메인 캐시는 바깥 트랜잭션까지 커밋된 뒤에만 지운다(사이트 편집 미리보기는 롤백되므로 운영 캐시를 지우지 않는다).
     *
     * @return array<string,mixed>|null 플래그가 바뀌었으면 저장한 theme_config 전체(아니면 null)
     */
    private function updateFlag(int $domainId, string $part, bool $on): ?array
    {
        $domain = $this->domainRepository->find($domainId);
        if (!$domain) {
            throw new \RuntimeException("도메인을 찾을 수 없습니다: {$domainId}");
        }

        $themeConfig = $domain->getThemeConfig();
        $parts = self::publishedParts($themeConfig);

        $newParts = $on
            ? array_values(array_unique(array_merge($parts, [$part])))
            : array_values(array_diff($parts, [$part]));

        if ($newParts === []) {
            unset($themeConfig[self::BUCKET]);
        } else {
            $themeConfig[self::BUCKET] = ['parts' => $newParts];
        }

        if (!$this->domainRepository->updateThemeConfig($domainId, $themeConfig) && $newParts !== $parts) {
            throw new \RuntimeException("렌더 플래그 저장에 실패했습니다: {$domainId}/{$part}");
        }

        $domainName = $domain->getDomain();
        $this->db->afterCommit(fn () => $this->domainResolver->invalidate($domainName));

        return $newParts !== $parts ? $themeConfig : null;
    }

    private function assertPart(string $part): void
    {
        if (!in_array($part, self::PARTS, true)) {
            throw new \InvalidArgumentException("지원하지 않는 프레임 파트: {$part}");
        }
    }
}
