<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Policy;

use Mublo\Contract\SiteEditor\SiteEditorPreviewOverlayInterface;
use Mublo\Core\Result\Result;
use Mublo\Entity\Member\Policy;
use Mublo\Service\Member\PolicyReadOverlay;

/**
 * 사이트 편집 미리보기 — 바꾼 약관이 약관 화면(/policy/view/{slug})과 회원가입 동의 화면에 보이게 한다.
 *
 * 코어 기능이지만 확장과 같은 미리보기 계약(SiteEditorPreviewOverlayInterface)으로 붙는다.
 * 새로 만든 정책은 롤백된 ID 대신 음수 임시 ID 로 둔다.
 */
final class PolicyPreviewOverlay implements SiteEditorPreviewOverlayInterface
{
    public function __construct(private readonly PolicyReadOverlay $overlay)
    {
    }

    public function resourceTypes(): array
    {
        return ['policy'];
    }

    public function load(int $domainId, array $resources): Result
    {
        $policies = [];
        $draft = 0;
        foreach ($resources as $id => $resource) {
            $values = $resource['after']['values'] ?? null;
            if (!is_array($values) || preg_match('/^policy:([1-9][0-9]*)$/D', (string) $id, $m) !== 1) {
                return Result::failure("약관 미리보기 자원이 올바르지 않습니다: {$id}");
            }
            $policyId = ($resource['created'] ?? false) === true ? --$draft : (int) $m[1];
            $policies[] = Policy::fromArray(['policy_id' => $policyId, 'domain_id' => $domainId] + $values);
        }
        $this->overlay->replace($domainId, $policies);
        return Result::success();
    }

    public function clear(): void
    {
        $this->overlay->clear();
    }
}
