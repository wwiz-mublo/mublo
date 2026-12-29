<?php
declare(strict_types=1);

namespace Mublo\Service\Frame;

use Mublo\Core\Event\EventDispatcher;
use Mublo\Core\Event\Rendering\FrameTemplateSourceCollectEvent;
use Mublo\Core\Rendering\CoreFrameTemplateSources;

/**
 * 헤더·푸터 템플릿에 쓸 수 있는 토큰 목록 — 코어 변수·슬롯과 켜진 확장이 알린 것.
 *
 * 프레임 편집기(팔레트), 프레임 AI(프롬프트·계약 검증), 사이트 편집 도구(frame.update)가 같은 목록을 쓴다.
 */
final class FrameTemplatePalette
{
    public function __construct(private readonly EventDispatcher $events)
    {
    }

    /**
     * @return list<array{name: string, kind: string, label: string, source: string}>
     */
    public function forDomain(int $domainId): array
    {
        $palette = CoreFrameTemplateSources::palette();

        /** @var FrameTemplateSourceCollectEvent $event */
        $event = $this->events->dispatch(new FrameTemplateSourceCollectEvent($domainId));
        foreach ($event->getVariables() as $name => $def) {
            $palette[] = ['name' => $name, 'kind' => 'variable', 'label' => $def['label'], 'source' => explode('.', $name)[0]];
        }
        foreach ($event->getSlots() as $name => $def) {
            $palette[] = ['name' => $name, 'kind' => 'slot', 'label' => $def['label'], 'source' => explode('.', $name)[0]];
        }

        return array_values($palette);
    }
}
