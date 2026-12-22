<?php

namespace App\Reporting\Application\Result;

use App\Reporting\Domain\Entity\ExpenseReport;
use DateTimeImmutable;
use DateTimeZone;

final readonly class ExpenseReportViewMapper
{
    public function __construct(private ExpenseReportAggregateMapper $aggregateMapper) {}

    public function map(ExpenseReport $report): ExpenseReportView
    {
        $settings = $report->getSettings();
        $timezone = new DateTimeZone((string) $settings->timezone);

        return new ExpenseReportView(
            $report->getId(),
            $report->getFamilyId(),
            $report->getCreatedByUserId(),
            $settings->reportingCurrency,
            self::dateInTimezone($settings->period->startDate, $timezone),
            self::dateInTimezone($settings->period->endDate, $timezone),
            $settings->timeGrouping,
            $settings->groupByStore,
            $settings->groupByCategory,
            $report->getRevision(),
            $report->getRateChoices(),
            $report->getStatus(),
            $report->getResult() === null ? null : $this->aggregateMapper->map($report->getResult()),
            $report->getFailureReason(),
        );
    }

    private static function dateInTimezone(string $date, DateTimeZone $timezone): DateTimeImmutable
    {
        $value = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $timezone);
        if ($value === false || $value->format('Y-m-d') !== $date) {
            throw new \LogicException('The persisted report period contains an invalid date.');
        }

        return $value;
    }
}
