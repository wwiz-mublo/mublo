<?php
declare(strict_types=1);

namespace Mublo\Contract\Policy;

/**
 * 관계 법령에 따라 보존하는 기록.
 *
 *   new PrivacyLegalRetention('계약 또는 청약철회 등에 관한 기록', '5년', '전자상거래 등에서의 소비자보호에 관한 법률')
 */
final class PrivacyLegalRetention
{
    public readonly string $record;
    public readonly string $period;
    public readonly string $law;

    public function __construct(string $record, string $period, string $law)
    {
        $this->record = PolicyText::required($record, 'record');
        $this->period = PolicyText::required($period, 'period');
        $this->law = PolicyText::required($law, 'law');
    }
}
