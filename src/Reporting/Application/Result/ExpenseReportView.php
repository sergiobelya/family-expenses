<?php

namespace App\Reporting\Application\Result;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Domain\ValueObject\ExpenseReportFailureReason;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use App\Reporting\Domain\ValueObject\ExpenseReportRateChoice;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;

final readonly class ExpenseReportView
{
    /**
     * @param list<ExpenseReportRateChoice> $rateChoices
     */
    public function __construct(
        public ExpenseReportId $id,
        public FamilyId $familyId,
        public UserId $createdByUserId,
        public CurrencyCode $reportingCurrency,
        public DateTimeImmutable $periodStart,
        public DateTimeImmutable $periodEnd,
        public ReportTimeGrouping $timeGrouping,
        public bool $groupByStore,
        public bool $groupByCategory,
        public int $revision,
        public array $rateChoices,
        public ExpenseReportStatus $status,
        public ?ExpenseReportAggregate $result,
        public ?ExpenseReportFailureReason $failureReason,
    ) {}

    public function choiceFor(CurrencyCode $sourceCurrency): ?ExpenseReportRateChoice
    {
        $key = (string) $sourceCurrency . ':' . (string) $this->reportingCurrency;
        foreach ($this->rateChoices as $choice) {
            if ($choice->key() === $key) {
                return $choice;
            }
        }

        return null;
    }
}
