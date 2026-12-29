<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Block;

use Mublo\Contract\SiteEditor\SiteEditorLink;
use Mublo\Contract\SiteEditor\SiteImagePublisherInterface;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditRejection;

/**
 * 이미지 블록 칸의 images — AI 자료(asset_id)를 본문용 공개 사본으로 바꿔 관리자 이미지 편집과 같은 모양으로 저장한다.
 *
 *     "images": [
 *       {"asset_id": 12, "mobile_asset_id": 13, "link_url": "/event", "link_target": "_blank", "title": "봄 세일", "desc": "3월 한 달"},
 *       {"index": 0, "link_url": "/new"}          ← 지금 칸의 0번 이미지를 두고 준 값만 고친다
 *     ]
 *
 * images 는 칸의 이미지 목록 전체를 이 순서로 바꾼다. 저장 모양(content_items)은 관리자 화면과 같다:
 * {pc_image, mo_image, link_url, link_win: "0"|"1", title, desc}.
 */
final class ImageColumnSpec
{
    public const MAX_IMAGES = 10;
    private const KEYS = ['asset_id', 'mobile_asset_id', 'index', 'link_url', 'link_target', 'title', 'desc'];
    private const TEXT_LIMITS = ['title' => 100, 'desc' => 300];

    public const DESCRIPTION = [
        'max' => self::MAX_IMAGES,
        'entry' => '{asset_id, mobile_asset_id?, link_url?, link_target?: _self|_blank, title?, desc?} 또는 {index: 지금 이미지 번호, 고칠 값}',
    ];
    public const NOTE = 'images 는 이미지 목록 전체를 이 순서로 바꾼다. 새 이미지는 assets 의 asset_id(서버가 가로 1920px 이하 사본을 만든다), 지금 이미지는 {"index": n}. 고치기에서 images 를 주지 않으면 이미지는 그대로다.';

    public function __construct(private readonly SiteImagePublisherInterface $publisher)
    {
    }

    /**
     * 검증 단계 — 모양과 자료가 있는지. 지금 칸이 몇 장인지는 실행 단계에서 본다.
     *
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    public function assert(int $domainId, mixed $images, bool $patch): void
    {
        if (!is_array($images) || !array_is_list($images) || $images === [] || count($images) > self::MAX_IMAGES) {
            throw self::invalid('images 는 이미지 1~' . self::MAX_IMAGES . '개 목록입니다.');
        }
        foreach ($images as $n => $entry) {
            if (!is_array($entry) || array_is_list($entry) || array_diff(array_keys($entry), self::KEYS) !== []) {
                throw self::invalid("images[{$n}] 에 쓸 수 있는 키: " . implode(', ', self::KEYS));
            }
            $hasAsset = array_key_exists('asset_id', $entry);
            $hasIndex = array_key_exists('index', $entry);
            if ($hasAsset === $hasIndex) {
                throw self::invalid("images[{$n}] 은 새 이미지(asset_id) 이거나 지금 이미지(index) 중 하나입니다.");
            }
            if ($hasIndex && (!$patch || !is_int($entry['index']) || $entry['index'] < 0 || $entry['index'] >= self::MAX_IMAGES)) {
                throw self::invalid("images[{$n}].index 는 이미지 칸을 고칠 때 지금 이미지 번호(0부터)로 씁니다.");
            }
            foreach (['asset_id', 'mobile_asset_id'] as $key) {
                if (!array_key_exists($key, $entry) || ($key === 'mobile_asset_id' && $entry[$key] === null)) {
                    continue;
                }
                if (!is_int($entry[$key]) || $entry[$key] < 1) {
                    throw self::invalid("images[{$n}].{$key} 는 assets 의 asset_id(정수)입니다.");
                }
                $this->publisher->assertPublishable($domainId, $entry[$key]);
            }
            $this->fields($entry, $n);
        }
    }

    /**
     * @param list<array<string, mixed>> $images 검증한 images
     * @param list<mixed> $current 지금 칸의 content_items(새 칸이면 [])
     * @param list<string> $warnings
     * @return list<array<string, string>>
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    public function build(int $domainId, array $images, array $current, array &$warnings): array
    {
        $items = [];
        foreach ($images as $n => $entry) {
            if (array_key_exists('index', $entry)) {
                $base = $current[$entry['index']] ?? null;
                if (!is_array($base) || !is_string($base['pc_image'] ?? null) || $base['pc_image'] === '') {
                    throw self::invalid("images[{$n}].index {$entry['index']} 번 이미지가 이 칸에 없습니다.");
                }
                $item = self::stored($base);
            } else {
                $item = ['pc_image' => '', 'mo_image' => '', 'link_url' => '', 'link_win' => '0', 'title' => '', 'desc' => ''];
                $item['pc_image'] = $this->publish($domainId, (int) $entry['asset_id'], $warnings);
            }
            if (array_key_exists('mobile_asset_id', $entry)) {
                $item['mo_image'] = $entry['mobile_asset_id'] === null ? '' : $this->publish($domainId, (int) $entry['mobile_asset_id'], $warnings);
            }
            $items[] = array_replace($item, $this->fields($entry, $n));
        }
        return $items;
    }

    /**
     * 칸의 지금 이미지 — snapshot 용.
     *
     * @param list<mixed> $items content_items
     * @return list<array<string, mixed>>
     */
    public static function describe(array $items): array
    {
        $view = [];
        foreach (array_values($items) as $index => $item) {
            if (!is_array($item)) {
                continue;
            }
            $stored = self::stored($item);
            $view[] = array_filter([
                'index' => $index,
                'pc_image' => $stored['pc_image'],
                'mo_image' => $stored['mo_image'],
                'link_url' => $stored['link_url'],
                'link_target' => $stored['link_url'] === '' ? '' : ($stored['link_win'] === '1' ? '_blank' : '_self'),
                'title' => $stored['title'],
                'desc' => $stored['desc'],
            ], static fn (mixed $v): bool => $v !== '');
        }
        return $view;
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, string> 관리자 화면이 쓰는 키만, 문자열로
     */
    private static function stored(array $item): array
    {
        $out = [];
        foreach (['pc_image', 'mo_image', 'link_url', 'link_win', 'title', 'desc'] as $key) {
            $value = $item[$key] ?? '';
            $out[$key] = is_scalar($value) ? (string) $value : '';
        }
        $out['link_win'] = $out['link_win'] === '1' ? '1' : '0';
        return $out;
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, string> 저장 키로 바꾼 링크·문구
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    private function fields(array $entry, int $n): array
    {
        $fields = [];
        if (array_key_exists('link_url', $entry)) {
            try {
                $fields['link_url'] = SiteEditorLink::normalize($entry['link_url']) ?? '';
            } catch (\InvalidArgumentException $e) {
                throw self::invalid("images[{$n}].link_url: " . $e->getMessage());
            }
        }
        if (array_key_exists('link_target', $entry)) {
            if (!in_array($entry['link_target'], ['_self', '_blank'], true)) {
                throw self::invalid("images[{$n}].link_target 은 _self·_blank 중 하나입니다.");
            }
            $fields['link_win'] = $entry['link_target'] === '_blank' ? '1' : '0';
        }
        foreach (self::TEXT_LIMITS as $key => $limit) {
            if (!array_key_exists($key, $entry)) {
                continue;
            }
            $text = $entry[$key] === null ? '' : (is_string($entry[$key]) ? trim($entry[$key]) : null);
            if ($text === null || mb_strlen($text) > $limit || preg_match('/[<>\x00-\x1F\x7F]/', $text) === 1) {
                throw self::invalid("images[{$n}].{$key} 는 태그·줄바꿈 없는 {$limit}자 이하 글입니다.");
            }
            $fields[$key] = $text;
        }
        return $fields;
    }

    /** @param list<string> $warnings */
    private function publish(int $domainId, int $assetId, array &$warnings): string
    {
        $image = $this->publisher->publish($domainId, $assetId, SiteImagePublisherInterface::PROFILE_CONTENT);
        array_push($warnings, ...$image['warnings']);
        return $image['url'];
    }

    private static function invalid(string $message): \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
    {
        return SiteEditRejection::of(SiteEditErrorCode::CONTENT_REJECTED, $message);
    }
}
