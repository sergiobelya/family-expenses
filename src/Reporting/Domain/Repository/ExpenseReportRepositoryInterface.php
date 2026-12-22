<?php

namespace App\Reporting\Domain\Repository;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Domain\Entity\ExpenseReport;
use App\Reporting\Domain\ValueObject\ExpenseReportId;

interface ExpenseReportRepositoryInterface
{
    public function create(ExpenseReport $report): void;

    public function find(
        FamilyId $familyId,
        UserId $createdByUserId,
        ExpenseReportId $reportId,
    ): ?ExpenseReport;

    public function delete(
        FamilyId $familyId,
        UserId $createdByUserId,
        ExpenseReportId $reportId,
    ): bool;

    /**
     * Returns false when the report revision no longer matches the expected revision.
     */
    public function save(ExpenseReport $report, int $expectedRevision): bool;
}
