<?php
declare(strict_types=1);

namespace Mublo\Plugin\AppConnect;

/**
 * 앱에 허용할 수 있는 기능과 단계. 뒤 단계는 앞 단계의 권한을 모두 담는다.
 *
 * DB 에는 단계 이름이 아니라 권한 범위(scope)를 저장한다. 단계를 나누거나 이름을 바꿔도 이미 등록한 앱의 권한은 그대로다.
 */
final class PermissionCatalog
{
    public const FEATURES = [
        'site_editor' => [
            'label' => '사이트 편집',
            'description' => '블록·메뉴·게시판·사이트 설정·스킨',
            'levels' => [
                'read' => ['label' => '보기만', 'scopes' => ['site_editor.read']],
                'preview' => ['label' => '미리보기까지', 'scopes' => ['site_editor.read', 'site_editor.plan']],
                'apply' => ['label' => '적용·되돌리기까지', 'scopes' => ['site_editor.read', 'site_editor.plan', 'site_editor.apply']],
            ],
        ],
    ];

    /**
     * 화면에서 고른 기능별 단계를 권한 범위로 바꾼다. 빈 단계는 허용하지 않는다는 뜻이다.
     *
     * @param array<mixed> $selection 기능 => 단계
     * @return list<string>
     * @throws \InvalidArgumentException 없는 기능·단계이거나 고른 것이 없을 때
     */
    public static function scopes(array $selection): array
    {
        $scopes = [];
        foreach ($selection as $feature => $level) {
            if ($level === '') {
                continue;
            }
            $granted = is_string($level) ? (self::FEATURES[$feature]['levels'][$level]['scopes'] ?? null) : null;
            if ($granted === null) {
                throw new \InvalidArgumentException('허용할 작업을 다시 골라 주세요.');
            }
            array_push($scopes, ...$granted);
        }
        if ($scopes === []) {
            throw new \InvalidArgumentException('앱에 허용할 작업을 하나 이상 골라 주세요.');
        }
        return $scopes;
    }

    /**
     * @param list<string> $scopes
     * @return list<string> 예: ["사이트 편집: 미리보기까지"]
     */
    public static function describe(array $scopes): array
    {
        $lines = [];
        foreach (self::FEATURES as $feature) {
            $label = null;
            foreach ($feature['levels'] as $level) {
                if (array_diff($level['scopes'], $scopes) === []) {
                    $label = $level['label'];
                }
            }
            if ($label !== null) {
                $lines[] = "{$feature['label']}: {$label}";
            }
        }
        return $lines;
    }
}
