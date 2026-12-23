<?php

namespace App\Reporting\Domain\Service;

use App\Reporting\Domain\Calculation\ExpenseReportTimeBucket;
use App\Reporting\Domain\Exception\ExpenseReportError;
use App\Reporting\Domain\Exception\InvalidExpenseReportException;
use App\Reporting\Domain\ValueObject\ExpenseReportPeriod;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use DateTimeZone;

final readonly class ExpenseReportTimeBucketFactory
{
    public function forExpense(string $purchaseDate, ReportTimeGrouping $grouping, ExpenseReportPeriod $period): ExpenseReportTimeBucket
    {
        if ($grouping === ReportTimeGrouping::ENTIRE_PERIOD) {
            return new ExpenseReportTimeBucket('period', null, null);
        }

        $date = $this->parseDate($purchaseDate);
        $start = $this->bucketStart($date, $grouping);
        $end = $this->bucketEnd($date, $start, $grouping);
        $startDate = $start->format('Y-m-d');
        $endDate = $end->format('Y-m-d');

        return new ExpenseReportTimeBucket(
            $startDate,
            max($startDate, $period->startDate),
            min($endDate, $period->endDate),
        );
    }

    private function parseDate(string $purchaseDate): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $purchaseDate, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $purchaseDate) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_EXPENSE_DATA);
        }

        return $date;
    }

    private function bucketStart(DateTimeImmutable $date, ReportTimeGrouping $grouping): DateTimeImmutable
    {
        return match ($grouping) {
            ReportTimeGrouping::DAY => $date,
            ReportTimeGrouping::WEEK => $date->modify('-' . ((int) $date->format('N') - 1) . ' days'),
            ReportTimeGrouping::MONTH => $date->modify('first day of this month'),
            ReportTimeGrouping::ENTIRE_PERIOD => throw new InvalidExpenseReportException(
                ExpenseReportError::INVALID_PERIOD,
            ),
        };
    }

    private function bucketEnd(
        DateTimeImmutable $date,
        DateTimeImmutable $start,
        ReportTimeGrouping $grouping,
    ): DateTimeImmutable {
        return match ($grouping) {
            ReportTimeGrouping::DAY => $date,
            ReportTimeGrouping::WEEK => $start->modify('+6 days'),
            ReportTimeGrouping::MONTH => $start->modify('last day of this month'),
            ReportTimeGrouping::ENTIRE_PERIOD => throw new InvalidExpenseReportException(
                ExpenseReportError::INVALID_PERIOD,
            ),
        };
    }
}
