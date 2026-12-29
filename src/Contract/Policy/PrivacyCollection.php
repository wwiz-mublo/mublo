<?php
declare(strict_types=1);

namespace Mublo\Contract\Policy;

/**
 * 처리 목적 하나와 그 목적으로 모으는 항목·보유기간.
 *
 *   new PrivacyCollection('게시판 이용', ['작성자 이름', '작성 IP'], '게시물 삭제 시까지')
 *
 * required=false 면 처리방침에 "선택" 으로 적힌다(동의하지 않아도 서비스를 쓸 수 있는 항목).
 */
final class PrivacyCollection
{
    public readonly string $purpose;
    /** @var list<string> */
    public readonly array $items;
    public readonly string $retention;

    /** @param list<string> $items */
    public function __construct(
        string $purpose,
        array $items,
        string $retention,
        public readonly bool $required = true,
    ) {
        $this->purpose = PolicyText::required($purpose, 'purpose');
        $this->items = PolicyText::list($items, 'items');
        $this->retention = PolicyText::required($retention, 'retention');
    }
}
