<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

final readonly class ExpenseReportCallback
{
    public function __construct(
        public string $action,
        public string $sessionId,
        public int $revision,
        public ?string $value = null,
    ) {}
}
