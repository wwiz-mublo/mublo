<?php
declare(strict_types=1);

namespace Mublo\Contract\Policy;

/**
 * 개인정보 제3자 제공: 받는 자, 받는 자의 이용 목적, 제공 항목, 받는 자의 보유기간.
 */
final class PrivacyThirdParty
{
    public readonly string $recipient;
    public readonly string $purpose;
    /** @var list<string> */
    public readonly array $items;
    public readonly string $retention;

    /** @param list<string> $items */
    public function __construct(string $recipient, string $purpose, array $items, string $retention)
    {
        $this->recipient = PolicyText::required($recipient, 'recipient');
        $this->purpose = PolicyText::required($purpose, 'purpose');
        $this->items = PolicyText::list($items, 'items');
        $this->retention = PolicyText::required($retention, 'retention');
    }
}
