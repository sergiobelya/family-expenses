<?php

namespace App\Reporting\Application\Api;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;

interface ExpenseReportCsvExportServiceInterface
{
    public function request(
        string $reportId,
        FamilyId $familyId,
        UserId $requestedByUserId,
        int $reportRevision,
        string $exportRequestId,
    ): void;
}
