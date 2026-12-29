<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Planner;

use Mublo\Service\AI\AiAssetService;
use Mublo\Contract\AI\AiGatewayInterface;
use Mublo\Contract\AI\AiRequest;
use Mublo\Service\SiteEditor\SiteEditActor;
use Mublo\Service\SiteEditor\SiteEditEngine;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditRejection;
use Mublo\Service\SiteEditor\SiteSnapshotBuilder;

/**
 * 웹 관리자 AI 입력창 — 운영자 요청을 사이트의 AI 설정(운영자 자신의 API 키)으로 변경안으로 만들고,
 * 엔진으로 검증·미리보기까지 한다. 적용은 운영자가 미리보기를 보고 따로 누른다.
 *
 * 엔진은 AI 를 모른다. 이 클래스는 외부 편집 앱과 같은 자리에 있는 엔진의 사용자다.
 * 거절된 변경안을 AI 에 다시 보내 고치게 하지 않는다 — 요청마다 운영자의 토큰이 들기 때문이다.
 *
 * @internal
 */
final class SiteEditPlanner
{
    public function __construct(
        private readonly AiGatewayInterface $ai,
        private readonly SiteSnapshotBuilder $snapshots,
        private readonly SiteEditPromptBuilder $prompts,
        private readonly SiteEditEngine $engine,
        // 없으면 운영자가 고른 이미지를 받지 않는다.
        private readonly ?AiAssetService $assets = null
    ) {
    }

    /** 한 요청에 고를 수 있는 이미지 수 */
    public const MAX_SELECTED_ASSETS = 5;

    public function isAvailable(int $domainId): bool
    {
        return $this->ai->isAvailable($domainId);
    }

    /**
     * @return array{
     *     reply:string, summary:string, change_set_id:?string, operations:list<array{op_id:string,tool:string,note:string}>,
     *     preview_token:?string, expires_at:?string, warnings:list<string>, model:string
     * }
     * @param list<int> $assetIds 운영자가 이 요청에 고른 이미지 자료(최대 MAX_SELECTED_ASSETS개). AI 에는 id·제목·크기만 간다
     * @param string $frame 편집 대상 — '' 이면 보고 있는 화면(블록·메뉴·설정), 'header'·'footer' 면 그 프레임
     * @throws \InvalidArgumentException 요청·화면이 상한을 넘음, 고른 이미지가 없거나 너무 많음
     * @throws \RuntimeException AI 설정이 없거나 AI 호출 실패
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException 변경안이 거절됨
     */
    public function plan(int $domainId, SiteEditActor $actor, string $request, string $focus, array $assetIds = [], string $frame = ''): array
    {
        if (!in_array($frame, ['', 'header', 'footer'], true)) {
            throw new \InvalidArgumentException('편집 대상은 화면·헤더·푸터 중 하나입니다.');
        }
        if (!$this->ai->isAvailable($domainId)) {
            throw new \RuntimeException('AI 설정에서 API 키를 등록하고 기능을 켜 주세요.');
        }
        $snapshot = $this->snapshots->build($domainId, $actor);
        $snapshot['selected_assets'] = $this->selectedAssets($domainId, $assetIds);
        $prompt = $this->prompts->build($snapshot, $request, $focus, $this->engine->toolCatalog(), $frame);
        $response = $this->ai->generate($domainId, new AiRequest($prompt['system'], $prompt['user'], $prompt['schema']));
        $answer = $response->getData();

        $reply = trim((string) ($answer['reply'] ?? ''));
        $summary = mb_substr(trim((string) ($answer['summary'] ?? '')), 0, 200);
        $operations = [];
        $notes = [];
        foreach (is_array($answer['operations'] ?? null) ? $answer['operations'] : [] as $index => $operation) {
            if (!is_array($operation)) {
                throw self::unreadable($index);
            }
            $opId = (string) ($operation['op_id'] ?? '');
            self::assertFrameScope((string) ($operation['tool'] ?? ''), $operation['target_json'] ?? null, $frame, $index);
            $operations[] = [
                'op_id' => $opId,
                'tool' => (string) ($operation['tool'] ?? ''),
                'target' => self::object($operation['target_json'] ?? null, $index),
                'input' => self::object($operation['input_json'] ?? null, $index),
            ];
            $notes[] = ['op_id' => $opId, 'tool' => (string) ($operation['tool'] ?? ''), 'note' => mb_substr(trim((string) ($operation['note'] ?? '')), 0, 200)];
        }

        $result = [
            'reply' => $reply,
            'summary' => $summary,
            'change_set_id' => null,
            'operations' => $notes,
            'preview_token' => null,
            'expires_at' => null,
            'warnings' => [],
            'model' => $response->getModel(),
        ];
        if ($operations === []) {
            return $result; // AI 가 바꿀 것이 없다고 답했다 — 묶음을 만들지 않는다
        }

        $validated = $this->engine->validate($domainId, [
            'schema_version' => 1,
            'summary' => $summary,
            'operations' => $operations,
        ], $actor);
        $preview = $this->engine->preview($domainId, $validated['change_set_id'], $actor);

        return [
            'change_set_id' => $validated['change_set_id'],
            'preview_token' => $preview['preview_token'],
            'expires_at' => $preview['expires_at'],
            'warnings' => $preview['warnings'],
        ] + $result;
    }

    /**
     * 헤더·푸터 도구는 운영자가 고른 파트에만 — 프롬프트에 원문을 싣지 않은 파트를 AI 가 짐작으로 덮어쓰지 않게 한다.
     *
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    private static function assertFrameScope(string $tool, mixed $targetJson, string $frame, int $index): void
    {
        if (!in_array($tool, SiteEditPromptBuilder::FRAME_TOOLS, true)) {
            return;
        }
        $part = self::object($targetJson, $index)['part'] ?? null;
        if ($frame === '' || $part !== $frame) {
            throw SiteEditRejection::of(
                SiteEditErrorCode::OPERATION_INVALID,
                '헤더·푸터는 편집 대상에서 그 파트를 고른 뒤에만 고칠 수 있습니다.'
            );
        }
    }

    /** @return array<string, mixed> */
    private static function object(mixed $json, int $index): array
    {
        if (!is_string($json)) {
            throw self::unreadable($index);
        }
        $json = trim($json);
        if ($json === '') {
            return [];
        }
        try {
            $value = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw self::unreadable($index);
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw self::unreadable($index);
        }
        return $value;
    }

    /**
     * @param array<mixed> $assetIds
     * @return list<array<string, mixed>>
     */
    private function selectedAssets(int $domainId, array $assetIds): array
    {
        if ($assetIds === []) {
            return [];
        }
        $ids = array_values(array_unique(array_map('intval', $assetIds)));
        if (count($ids) > self::MAX_SELECTED_ASSETS) {
            throw new \InvalidArgumentException('이미지는 한 번에 ' . self::MAX_SELECTED_ASSETS . '개까지 고를 수 있습니다.');
        }
        $found = $this->assets?->findImages($domainId, $ids) ?? [];
        if (count($found) !== count($ids)) {
            throw new \InvalidArgumentException('고른 이미지를 찾을 수 없습니다. 자료함을 새로 불러와 다시 골라 주세요.');
        }
        return $found;
    }

    private static function unreadable(int $index): \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
    {
        return SiteEditRejection::of(SiteEditErrorCode::PLAN_SCHEMA_INVALID, 'AI 응답의 ' . ($index + 1) . '번째 작업을 읽지 못했습니다. 다시 요청해 주세요.');
    }
}
