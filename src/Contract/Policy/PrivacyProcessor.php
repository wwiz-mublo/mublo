<?php
declare(strict_types=1);

namespace Mublo\Contract\Policy;

/**
 * 개인정보 처리 위탁: 위탁받는 자와 맡기는 업무.
 *
 *   new PrivacyProcessor('(주)예시페이', '결제 처리')
 */
final class PrivacyProcessor
{
    public readonly string $company;
    public readonly string $task;

    public function __construct(string $company, string $task)
    {
        $this->company = PolicyText::required($company, 'company');
        $this->task = PolicyText::required($task, 'task');
    }
}
