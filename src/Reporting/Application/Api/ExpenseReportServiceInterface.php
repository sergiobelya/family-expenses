<?php

namespace App\Reporting\Application\Api;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Result\ExpenseReportView;
use App\Reporting\Domain\Entity\ExpenseReport;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use App\Reporting\Domain\ValueObject\ExpenseReportRateChoice;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;

interface ExpenseReportServiceInterface
{
    public function create(
        FamilyId $familyId,
        UserId $createdByUserId,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd,
        ReportTimeGrouping $timeGrouping,
        bool $groupByStore = false,
        bool $groupByCategory = false,
        ?string $idempotencyKey = null,
    ): ExpenseReportView;

    public function createFrom(
        ExpenseReportId $sourceReportId,
        FamilyId $familyId,
        UserId $createdByUserId,
        int $expectedRevision,
        ?string $idempotencyKey = null,
    ): ExpenseReportView;

    public function find(string $reportId, FamilyId $familyId, UserId $createdByUserId): ?ExpenseReportView;

    public function updateSettings(
        string $reportId,
        FamilyId $familyId,
        UserId $createdByUserId,
        int $expectedRevision,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd,
        ReportTimeGrouping $timeGrouping,
        bool $groupByStore,
        bool $groupByCategory,
    ): ExpenseReportView;

    public function setRateChoice(
        string $reportId,
        FamilyId $familyId,
        UserId $createdByUserId,
        int $expectedRevision,
        ExpenseReportRateChoice $choice,
    ): ExpenseReportView;

    /**
     * @param list<ExpenseReportRateChoice> $choices
     */
    public function setRateChoices(
        string $reportId,
        FamilyId $familyId,
        UserId $createdByUserId,
        int $expectedRevision,
        array $choices,
    ): ExpenseReportView;

    public function requireOwned(string $reportId, FamilyId $familyId, UserId $createdByUserId): ExpenseReport;
}
