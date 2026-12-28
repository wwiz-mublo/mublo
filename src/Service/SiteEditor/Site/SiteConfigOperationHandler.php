<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Site;

use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Contract\SiteEditor\SiteEditorToolOptionsInterface;
use Mublo\Core\Rendering\ThemeSkinPolicy;
use Mublo\Core\Result\Result;
use Mublo\Service\Domain\DomainSettingsService;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditRejection;

/**
 * site.update·company.update·theme.apply 도구 — 사이트 설정 일부, 회사 정보, 프론트 스킨을 고친다.
 *
 * | 도구 | target | input |
 * |---|---|---|
 * | site.update | {} | SITE_FIELDS 중 고칠 것 |
 * | company.update | {} | COMPANY_FIELDS 중 고칠 것. 빈 문자열은 지운다 |
 * | theme.apply | {} | THEME_FIELDS 중 바꿀 스킨 {frame: "basic", ...} |
 *
 * - 운영 설정(관리자 메일·가입·비밀번호 정책·검색·시간대 등)은 다루지 않는다. 화면 모습에 관한 키만 연다.
 * - 관리자 스킨(admin)과 패키지 프레임 오버라이드는 다루지 않는다.
 * - super_ 스킨은 최고관리자만 고를 수 있다. 저장 경로가 SUPER 도메인 여부를 한 번 더 본다.
 *
 * 저장은 기존 설정 저장 경로(DomainSettingsService)로 하고, 자원은 그 경로가 기록하는 config:site·config:company·config:theme 다.
 */
final class SiteConfigOperationHandler implements SiteEditorOperationHandlerInterface, SiteEditorToolOptionsInterface
{
    public const TOOLS = ['site.update', 'company.update', 'theme.apply'];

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

    /** theme.apply 로 바꿀 수 있는 theme_config 키(프론트 스킨). */
    public const THEME_FIELDS = ['frame', 'index', 'member', 'auth', 'mypage', 'policy', 'search'];

    private const LAYOUT_TYPES = ['full', 'left-sidebar', 'right-sidebar', 'three-column'];

    public function __construct(private readonly DomainSettingsService $settings)
    {
    }

    public function supports(string $tool, array $operation, SiteEditContext $context): bool
    {
        return in_array($tool, self::TOOLS, true);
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
            throw new \LogicException('site.update·company.update·theme.apply must run inside a site mutation context.');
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
