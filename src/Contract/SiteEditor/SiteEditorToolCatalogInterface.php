<?php
declare(strict_types=1);

namespace Mublo\Contract\SiteEditor;

/**
 * 패키지·플러그인 operation handler 가 자기 도구를 카탈로그에 알리는 선택 계약.
 *
 * 코어 카탈로그(SiteEditProtocol::TOOLS)에 없는 도구는 이 설명이 있어야 capabilities·AI 프롬프트에 나온다.
 * 코어 도구 이름과 겹치는 항목, 형식이 맞지 않는 항목은 무시된다.
 * 도구 이름은 `영문소문자_.동사` 꼴(예: faq.add, faq_category.update)로 짓는다.
 */
interface SiteEditorToolCatalogInterface
{
    /**
     * @return array<string, array{group:string,target:string,input:string,summary:string}> 도구 → 설명
     */
    public function toolCatalog(): array;
}
