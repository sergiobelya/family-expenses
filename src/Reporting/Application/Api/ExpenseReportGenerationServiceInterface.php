<?php

namespace App\Reporting\Application\Api;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Result\ExpenseReportView;
use App\Reporting\Domain\ValueObject\ExpenseReportFailureReason;
use App\Reporting\Domain\ValueObject\ExpenseReportId;

interface ExpenseReportGenerationServiceInterface
{
    public function generate(
        ExpenseReportId $reportId,
        FamilyId $familyId,
        UserId $requestedByUserId,
        int $expectedRevision,
        bool $retry = false,
    ): ExpenseReportView;

    public function markFailedAfterRetries(
        ExpenseReportId $reportId,
        FamilyId $familyId,
        UserId $requestedByUserId,
        int $generationRevision,
        ExpenseReportFailureReason $reason,
    ): ?ExpenseReportView;
}
