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
            'description' => '블록·페이지·메뉴·게시판·사이트 설정·회사 정보·검색 노출 정보·로고와 아이콘 이미지·스킨·헤더와 푸터·FAQ·팝업·배너',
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
     * 목록 필터 값 "기능:단계"를 그 단계까지만 허용한 앱을 찾는 조건으로 바꾼다.
     *
     * @return array{with:list<string>,without:list<string>}|null 없는 값이면 null
     */
    public static function levelScopes(string $value): ?array
    {
        [$feature, $level] = explode(':', $value, 2) + [1 => ''];
        $levels = self::FEATURES[$feature]['levels'] ?? [];
        if (!isset($levels[$level])) {
            return null;
        }
        $with = $levels[$level]['scopes'];
        $all = array_unique(array_merge(...array_values(array_column($levels, 'scopes'))));
        return ['with' => $with, 'without' => array_values(array_diff($all, $with))];
    }

    /**
     * @param list<string> $scopes
     * @return list<string> 예: ["사이트 편집: 미리보기까지"]
     */
    public static function describe(array $scopes): array
    {
        $lines = [];
        foreach (self::levels($scopes) as $feature => $level) {
            $lines[] = self::FEATURES[$feature]['label'] . ': ' . self::FEATURES[$feature]['levels'][$level]['label'];
        }
        return $lines;
    }

    /**
     * @param list<string> $scopes
     * @return array<string, string> 허용한 기능 => 가장 높은 단계. 예: ["site_editor" => "preview"]
     */
    public static function levels(array $scopes): array
    {
        $levels = [];
        foreach (self::FEATURES as $key => $feature) {
            foreach ($feature['levels'] as $level => $definition) {
                if (array_diff($definition['scopes'], $scopes) === []) {
                    $levels[$key] = $level;
                }
            }
        }
        return $levels;
    }
}
