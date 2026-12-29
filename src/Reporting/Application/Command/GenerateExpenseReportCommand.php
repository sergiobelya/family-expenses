<?php

namespace App\Reporting\Application\Command;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Domain\ValueObject\ExpenseReportId;

final readonly class GenerateExpenseReportCommand
{
    public function __construct(
        public ExpenseReportId $reportId,
        public FamilyId $familyId,
        public UserId $requestedByUserId,
        public int $expectedRevision,
        public bool $retry = false,
    ) {}
}
