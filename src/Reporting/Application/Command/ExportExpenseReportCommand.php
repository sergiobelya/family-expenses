<?php

namespace App\Reporting\Application\Command;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Export\ExpenseReportExportFormat;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use InvalidArgumentException;

final readonly class ExportExpenseReportCommand
{
    public function __construct(
        public ExpenseReportExportFormat $format,
        public ExpenseReportId $reportId,
        public FamilyId $familyId,
        public UserId $requestedByUserId,
        public int $reportRevision,
        public string $exportRequestId,
    ) {
        if (trim($exportRequestId) === '' || $reportRevision < 1) {
            throw new InvalidArgumentException('Invalid expense report export request.');
        }
    }
}
