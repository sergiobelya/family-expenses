<?php

namespace App\Reporting\Application\Api;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Export\ExpenseReportExportFormat;

interface ExpenseReportExportServiceInterface
{
    public function request(
        ExpenseReportExportFormat $format,
        string $reportId,
        FamilyId $familyId,
        UserId $requestedByUserId,
        int $reportRevision,
        string $exportRequestId,
    ): void;
}
