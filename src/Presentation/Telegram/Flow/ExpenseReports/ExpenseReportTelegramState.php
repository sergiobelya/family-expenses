<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Domain\ValueObject\ExpenseReportId;

final readonly class ExpenseReportTelegramState
{
    public function __construct(
        public ExpenseReportId $reportId,
        public FamilyId $familyId,
        public UserId $userId,
        public int $telegramUserId,
        public int $chatId,
        public string $language,
        public string $familyName,
        public ?int $progressMessageId,
        public int $revision,
    ) {}
}
