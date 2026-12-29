<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Site;

use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Contract\SiteEditor\SiteEditorToolOptionsInterface;
use Mublo\Contract\SiteEditor\SiteImagePublisherInterface;
use Mublo\Core\Rendering\ThemeSkinPolicy;
use Mublo\Core\Result\Result;
use Mublo\Helper\Sns\SnsHelper;
use Mublo\Service\Domain\DomainSettingsService;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditRejection;

/**
 * site.update·company.update·seo.update·site.images·theme.apply 도구 — 사이트 설정 일부, 회사 정보, 검색·공유 정보,
 * 로고·파비콘·공유 이미지, 프론트 스킨을 고친다.
 *
 * | 도구 | target | input |
 * |---|---|---|
 * | site.update | {} | SITE_FIELDS 중 고칠 것 |
 * | company.update | {} | COMPANY_FIELDS 중 고칠 것. 빈 문자열은 지운다 |
 * | seo.update | {} | SEO_FIELDS 중 고칠 것. sns_channels 는 목록 전체를 바꾼다 |
 * | site.images | {} | IMAGE_FIELDS 중 바꿀 것 — {"asset_id": AI 자산 ID} 또는 null(지움) |
 * | theme.apply | {} | THEME_FIELDS 중 바꿀 스킨 {frame: "basic", ...} |
 *
 * - 운영 설정(관리자 메일·가입·비밀번호 정책·검색·시간대 등)은 다루지 않는다. 화면 모습에 관한 키만 연다.
 * - 관리자 스킨(admin)과 패키지 프레임 오버라이드는 다루지 않는다.
 * - SEO 중 분석·추적 코드, 사용자 스크립트, 사이트 소유 확인 코드, robots.txt 는 다루지 않는다(사이트 밖으로 데이터를
 *   보내거나 스크립트를 싣는 값이다).
 * - site.images 는 AI 자산을 SiteImagePublisherInterface 로 공개 사본으로 만든 뒤 그 경로를 seo_config 에 저장한다.
 *   seo.update 와 같은 config:seo 자원이라, 두 도구 모두 되돌리기 값에 SEO_BUCKET_FIELDS 전부를 남긴다
 *   (같은 묶음에서 둘 다 쓰면 엔진이 처음 before·마지막 after 를 남기기 때문).
 * - super_ 스킨은 최고관리자만 고를 수 있다. 저장 경로가 SUPER 도메인 여부를 한 번 더 본다.
 *
 * 저장은 기존 설정 저장 경로(DomainSettingsService)로 하고, 자원은 그 경로가 기록하는 config:site·config:company·config:seo·config:theme 다.
 */
final class SiteConfigOperationHandler implements SiteEditorOperationHandlerInterface, SiteEditorToolOptionsInterface
{
    public const TOOLS = ['site.update', 'company.update', 'seo.update', 'site.images', 'theme.apply'];

    /** site.update 로 고칠 수 있는 site_config 키. */
    public const SITE_FIELDS = [
        'site_title', 'site_subtitle', 'primary_color',
        'layout_type', 'layout_left_width', 'layout_right_width',
        'sidebar_left_mobile', 'sidebar_right_mobile',
        'layout_max_width', 'content_max_width', 'use_main_layout',
        'front_theme_default',
    ];

    /** company.update 로 고칠 수 있는 company_config 키 — 관리자 '회사 정보' 화면과 같다. */
    public const COMPANY_FIELDS = [
        'name', 'owner', 'tel', 'fax', 'email', 'business_number', 'tongsin_number',
        'zipcode', 'address', 'address_detail', 'privacy_officer', 'privacy_email', 'cs_tel', 'cs_time',
    ];

    /** seo.update 로 고칠 수 있는 seo_config 키 — 관리자 'SEO' 화면의 기본 메타 정보와 SNS 채널. */
    public const SEO_FIELDS = ['meta_title', 'meta_description', 'meta_keywords', 'sns_channels'];

    /** site.images 로 바꾸는 seo_config 키 → 공개 사본 용도 */
    public const IMAGE_FIELDS = [
        'logo_pc' => SiteImagePublisherInterface::PROFILE_LOGO,
        'logo_mobile' => SiteImagePublisherInterface::PROFILE_LOGO,
        'favicon' => SiteImagePublisherInterface::PROFILE_FAVICON,
        'app_icon' => SiteImagePublisherInterface::PROFILE_APP_ICON,
        'og_image' => SiteImagePublisherInterface::PROFILE_OG_IMAGE,
    ];

    /** config:seo 되돌리기 값 — seo.update·site.images 가 함께 남긴다. */
    public const SEO_BUCKET_FIELDS = [...self::SEO_FIELDS, 'logo_pc', 'logo_mobile', 'favicon', 'app_icon', 'og_image'];

    private const SEO_TEXT_LIMITS = ['meta_title' => 100, 'meta_description' => 300, 'meta_keywords' => 300];
    private const MAX_SNS_CHANNELS = 20;
    private const MAX_URL_LENGTH = 255;

    /** theme.apply 로 바꿀 수 있는 theme_config 키(프론트 스킨). */
    public const THEME_FIELDS = ['frame', 'index', 'member', 'auth', 'mypage', 'policy', 'search'];

    private const LAYOUT_TYPES = ['full', 'left-sidebar', 'right-sidebar', 'three-column'];

    public function __construct(
        private readonly DomainSettingsService $settings,
        private readonly ?SiteImagePublisherInterface $images = null
    ) {
    }

    public function supports(string $tool, array $operation, SiteEditContext $context): bool
    {
        return in_array($tool, self::TOOLS, true) && ($tool !== 'site.images' || $this->images !== null);
    }

    public function priority(): int
    {
        return 0;
    }

    public function toolOptions(string $tool, int $domainId): array
    {
        if ($tool === 'site.update') {
            return [
                'layout_type' => array_map(static fn (string $v): array => ['value' => $v, 'label' => $v], self::LAYOUT_TYPES),
                'front_theme_default' => array_map(static fn (string $v): array => ['value' => $v, 'label' => $v], DomainSettingsService::FRONT_THEME_MODES),
            ];
        }
        if ($tool === 'seo.update') {
            return ['sns_channels' => array_map(
                static fn (string $type, string $label): array => ['value' => $type, 'label' => $label],
                array_keys(SnsHelper::getTypeOptions()),
                array_values(SnsHelper::getTypeOptions())
            )];
        }
        if ($tool !== 'theme.apply') {
            return [];
        }
        $current = $this->settings->getThemeConfig($domainId);
        $options = [];
        foreach (self::THEME_FIELDS as $component) {
            $options[$component] = [];
            foreach (ThemeSkinPolicy::installedSkins($component) as $skin) {
                // super_ 스킨은 최고관리자만 고를 수 있어 선택지에서 뺀다.
                if (ThemeSkinPolicy::isSuperOnly($skin)) {
                    continue;
                }
                $options[$component][] = ['value' => $skin, 'label' => $skin, 'current' => ($current[$component] ?? null) === $skin];
            }
        }
        return $options;
    }

    public function validate(array $operation, SiteEditContext $context): array
    {
        $tool = (string) $operation['tool'];
        if ((array) $operation['target'] !== []) {
            throw $this->invalid("{$tool} 의 target 은 빈 객체 {} 입니다.");
        }
        $input = (array) $operation['input'];
        if ($input === []) {
            throw $this->invalid("{$tool} 에는 바꿀 값이 필요합니다.");
        }
        if ($tool === 'site.update') {
            $this->assertSiteValues($input);
        } elseif ($tool === 'company.update') {
            $operation['input'] = $this->companyValues($input);
        } elseif ($tool === 'seo.update') {
            $operation['input'] = $this->seoValues($input);
        } elseif ($tool === 'site.images') {
            $this->assertImageValues($input, $context->domainId);
        } else {
            $this->assertThemeValues($input, (bool) ($context->snapshot['actor']['is_super'] ?? false));
        }
        return $operation;
    }

    public function preview(array $operation, SiteEditContext $context): SiteEditorOperationResult
    {
        // 엔진이 롤백되는 트랜잭션 안에서 부른다 — 적용과 같은 코드를 지난다.
        return $this->apply($operation, $context);
    }

    public function apply(array $operation, SiteEditContext $context): SiteEditorOperationResult
    {
        $mutation = $context->mutationContext;
        if ($mutation === null) {
            throw new \LogicException('site config tools must run inside a site mutation context.');
        }
        $operation = $this->validate($operation, $context);
        $input = (array) $operation['input'];
        $domainId = $context->domainId;

        if ($operation['tool'] === 'site.update') {
            $before = self::pick($this->settings->getSiteConfig($domainId), self::SITE_FIELDS);
            $this->ensure($this->settings->updateSiteConfig($domainId, $input, $mutation));
            $after = self::pick($this->settings->getSiteConfig($domainId), self::SITE_FIELDS);
            return $this->result('site', $before, $after, array_keys($input));
        }
        if ($operation['tool'] === 'company.update') {
            $before = self::pick($this->settings->getCompanyConfig($domainId), self::COMPANY_FIELDS);
            $this->ensure($this->settings->updateCompanyConfig($domainId, $input, $mutation));
            $after = self::pick($this->settings->getCompanyConfig($domainId), self::COMPANY_FIELDS);
            return $this->result('company', $before, $after, array_keys($input));
        }
        if ($operation['tool'] === 'seo.update') {
            $before = self::pick($this->settings->getSeoConfig($domainId), self::SEO_BUCKET_FIELDS);
            $this->ensure($this->settings->updateSeoConfig($domainId, $input, $mutation));
            $after = self::pick($this->settings->getSeoConfig($domainId), self::SEO_BUCKET_FIELDS);
            return $this->result('seo', $before, $after, array_keys($input));
        }
        if ($operation['tool'] === 'site.images') {
            $values = [];
            $published = [];
            $warnings = [];
            foreach ($input as $field => $choice) {
                if ($choice === null) {
                    $values[$field] = '';
                    $published[$field] = null;
                    continue;
                }
                $image = $this->images?->publish($domainId, (int) $choice['asset_id'], self::IMAGE_FIELDS[$field])
                    ?? throw new \LogicException('site.images needs an image publisher.');
                $values[$field] = $image['url'];
                $published[$field] = $image['url'];
                $warnings = [...$warnings, ...$image['warnings']];
            }
            $before = self::pick($this->settings->getSeoConfig($domainId), self::SEO_BUCKET_FIELDS);
            $this->ensure($this->settings->updateSeoConfig($domainId, $values, $mutation));
            $after = self::pick($this->settings->getSeoConfig($domainId), self::SEO_BUCKET_FIELDS);
            $result = $this->result('seo', $before, $after, array_keys($input));
            return new SiteEditorOperationResult($result->result + ['images' => $published], $result->resourceChanges, array_values(array_unique($warnings)));
        }

        $before = self::pick($this->settings->getThemeConfig($domainId), self::THEME_FIELDS);
        $this->ensure($this->settings->updateThemeConfig($domainId, $input, $mutation), SiteEditErrorCode::CONTENT_REJECTED);
        $after = self::pick($this->settings->getThemeConfig($domainId), self::THEME_FIELDS);
        return $this->result('theme', $before, $after, array_keys($input));
    }

    /**
     * 되돌리기용 이전 값은 다룰 수 있는 키 전부를 기본값이 채워진 읽기로 남긴다.
     * 저장 경로가 부분 병합이라, 없던 키도 기본값으로 다시 써야 같은 화면이 된다.
     *
     * @param array<string, mixed> $config
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    public static function pick(array $config, array $fields): array
    {
        $picked = [];
        foreach ($fields as $field) {
            $picked[$field] = $config[$field] ?? null;
        }
        return $picked;
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param list<string> $updated
     */
    private function result(string $bucket, array $before, array $after, array $updated): SiteEditorOperationResult
    {
        return new SiteEditorOperationResult(
            ['updated' => $updated],
            [[
                'resource_id' => 'config:' . $bucket,
                'resource_type' => 'config',
                'restore_phase' => 0,
                'bucket' => $bucket,
                'before' => ['values' => $before],
                'after' => ['values' => $after],
            ]]
        );
    }

    /**
     * @param array<string, mixed> $values
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    private function assertSiteValues(array $values): void
    {
        $unknown = array_diff(array_keys($values), self::SITE_FIELDS);
        if ($unknown !== []) {
            throw $this->invalid('site.update 로 바꿀 수 없는 설정입니다: ' . implode(', ', $unknown));
        }
        foreach ($values as $field => $value) {
            $valid = match ($field) {
                'site_title' => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 100,
                'site_subtitle' => is_string($value) && mb_strlen($value) <= 200,
                // <style> 안에 그대로 들어가므로 색 표기만 받는다.
                'primary_color' => $value === null || $value === ''
                    || (is_string($value) && preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/Di', $value) === 1),
                'layout_type' => in_array($value, self::LAYOUT_TYPES, true),
                'layout_left_width', 'layout_right_width' => is_int($value) && $value >= 0 && $value <= 1000,
                'layout_max_width', 'content_max_width' => is_int($value) && $value >= 0 && $value <= 5000,
                'sidebar_left_mobile', 'sidebar_right_mobile', 'use_main_layout' => is_bool($value),
                'front_theme_default' => in_array($value, DomainSettingsService::FRONT_THEME_MODES, true),
                default => false,
            };
            if (!$valid) {
                throw $this->invalid("사이트 설정 {$field} 값이 올바르지 않습니다.");
            }
        }
    }

    /**
     * @param array<string, mixed> $values
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    private function assertImageValues(array $values, int $domainId): void
    {
        $unknown = array_diff(array_keys($values), array_keys(self::IMAGE_FIELDS));
        if ($unknown !== []) {
            throw $this->invalid('site.images 로 바꿀 수 없는 이미지입니다: ' . implode(', ', $unknown));
        }
        foreach ($values as $field => $choice) {
            if ($choice !== null && (!is_array($choice) || array_keys($choice) !== ['asset_id'] || !is_int($choice['asset_id']) || $choice['asset_id'] < 1)) {
                throw $this->invalid("site.images 의 {$field} 는 {\"asset_id\": AI 자산 ID} 이거나 null(지움)입니다.");
            }
            if ($choice !== null) {
                $this->images?->assertPublishable($domainId, $choice['asset_id']);
            }
        }
    }

    /**
     * 화면 하단·약관·검색 결과 데이터에 들어가는 값이라 태그 없는 글만 받는다. 줄바꿈은 상담시간에만 쓴다.
     *
     * @param array<string, mixed> $values
     * @return array<string, string> 앞뒤 공백을 뺀 값
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    private function companyValues(array $values): array
    {
        $unknown = array_diff(array_keys($values), self::COMPANY_FIELDS);
        if ($unknown !== []) {
            throw $this->invalid('company.update 로 바꿀 수 없는 정보입니다: ' . implode(', ', $unknown));
        }
        $clean = [];
        foreach ($values as $field => $value) {
            $multiline = $field === 'cs_time';
            $value = is_string($value) ? trim(str_replace("\r\n", "\n", $value)) : null;
            if ($value === null
                || mb_strlen($value) > ($multiline ? 500 : 200)
                || preg_match($multiline ? '/[<>]|[^\P{Cc}\n]/u' : '/[<>]|\p{Cc}/u', $value) !== 0
                || (in_array($field, ['email', 'privacy_email'], true) && $value !== '' && filter_var($value, FILTER_VALIDATE_EMAIL) === false)) {
                throw $this->invalid("회사 정보 {$field} 값이 올바르지 않습니다.");
            }
            $clean[$field] = $value;
        }
        return $clean;
    }

    /**
     * 검색 결과·공유 미리보기의 meta 태그에 들어가는 값이라 태그·제어 문자 없는 한 줄만 받는다.
     * SNS 채널은 관리자 화면처럼 {type, url} 목록 전체를 바꾸고, 주소는 http(s) 만 받는다(화면 링크가 된다).
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    private function seoValues(array $values): array
    {
        $unknown = array_diff(array_keys($values), self::SEO_FIELDS);
        if ($unknown !== []) {
            throw $this->invalid('seo.update 로 바꿀 수 없는 설정입니다: ' . implode(', ', $unknown) . '. 분석·추적 코드와 스크립트는 관리자 화면에서만 바꿉니다.');
        }
        $clean = [];
        foreach ($values as $field => $value) {
            if ($field === 'sns_channels') {
                $clean[$field] = $this->snsChannels($value);
                continue;
            }
            $value = is_string($value) ? trim($value) : null;
            if ($value === null || mb_strlen($value) > self::SEO_TEXT_LIMITS[$field] || preg_match('/[<>]|\p{Cc}/u', $value) !== 0) {
                throw $this->invalid("SEO 설정 {$field} 는 태그·줄바꿈 없는 " . self::SEO_TEXT_LIMITS[$field] . '자 이하 글입니다.');
            }
            $clean[$field] = $value;
        }
        return $clean;
    }

    /**
     * @return list<array{type: string, url: string}>
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    private function snsChannels(mixed $channels): array
    {
        if (!is_array($channels) || !array_is_list($channels) || count($channels) > self::MAX_SNS_CHANNELS) {
            throw $this->invalid('sns_channels 는 {type, url} 목록입니다(최대 ' . self::MAX_SNS_CHANNELS . '개, 비우면 모두 지움).');
        }
        $clean = [];
        foreach ($channels as $channel) {
            $type = is_array($channel) ? ($channel['type'] ?? null) : null;
            $url = is_array($channel) && is_string($channel['url'] ?? null) ? trim($channel['url']) : '';
            if (!is_array($channel) || array_diff(array_keys($channel), ['type', 'url']) !== []
                || !is_string($type) || SnsHelper::getType($type) === null) {
                throw $this->invalid('sns_channels 의 type 은 ' . implode(', ', array_keys(SnsHelper::getTypes())) . ' 중 하나입니다.');
            }
            if (strlen($url) > self::MAX_URL_LENGTH || preg_match('#^https?://[^\s"<>]+$#i', $url) !== 1) {
                throw $this->invalid("sns_channels 의 {$type} 주소는 http(s):// 로 시작하는 주소입니다.");
            }
            $clean[] = ['type' => $type, 'url' => $url];
        }
        return $clean;
    }

    /**
     * @param array<string, mixed> $values
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    private function assertThemeValues(array $values, bool $isSuper): void
    {
        $unknown = array_diff(array_keys($values), self::THEME_FIELDS);
        if ($unknown !== []) {
            throw $this->invalid('theme.apply 로 바꿀 수 없는 스킨 자리입니다: ' . implode(', ', $unknown));
        }
        foreach ($values as $component => $skin) {
            if (!ThemeSkinPolicy::isValidName($skin)) {
                throw $this->invalid("스킨 이름 형식이 올바르지 않습니다: {$component}");
            }
            if (ThemeSkinPolicy::isSuperOnly($skin) && !$isSuper) {
                throw SiteEditRejection::of(SiteEditErrorCode::PERMISSION_DENIED, "최고관리자 전용 스킨입니다: {$skin}", 'config:theme');
            }
            if (!ThemeSkinPolicy::componentExists($component, $skin)) {
                throw SiteEditRejection::of(SiteEditErrorCode::TARGET_NOT_FOUND, "{$component} 스킨 {$skin} 이(가) 없습니다.", 'config:theme');
            }
        }
    }

    /** @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException */
    private function ensure(Result $result, string $code = SiteEditErrorCode::OPERATION_FAILED): void
    {
        if ($result->isFailure()) {
            throw SiteEditRejection::of($code, $result->getMessage());
        }
    }

    private function invalid(string $message): \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
    {
        return SiteEditRejection::of(SiteEditErrorCode::OPERATION_INVALID, $message);
    }
}
