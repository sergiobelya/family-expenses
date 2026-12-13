<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Domain\ValueObject\Timezone;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

final readonly class ExpenseReportPeriodParser
{
    public function __construct(private ClockInterface $clock) {}

    public function currentMonth(Timezone $timezone): ExpenseReportPeriod
    {
        $localNow = $this->clock->now()->setTimezone($timezone->toDateTimeZone());
        $start = $localNow->modify('first day of this month')->format('Y-m-d');
        $end = $localNow->modify('last day of this month')->format('Y-m-d');

        return new ExpenseReportPeriod(self::utcDate($start), self::utcDate($end));
    }

    public function parseMonth(string $value): ExpenseReportPeriod
    {
        $month = $this->monthDate(trim($value));

        return new ExpenseReportPeriod(
            self::utcDate($month->format('Y-m-01')),
            self::utcDate($month->modify('last day of this month')->format('Y-m-d')),
        );
    }

    public function parseMonthRange(string $value): ExpenseReportPeriod
    {
        if (preg_match('/^(\d{4}-\d{2})\s+to\s+(\d{4}-\d{2})$/i', trim($value), $matches) !== 1) {
            throw new InvalidArgumentException('Invalid report month range.');
        }

        $start = $this->monthDate($matches[1]);
        $end = $this->monthDate($matches[2]);

        return new ExpenseReportPeriod(
            self::utcDate($start->format('Y-m-01')),
            self::utcDate($end->modify('last day of this month')->format('Y-m-d')),
        );
    }

    public function parseExactDates(string $value, Timezone $timezone): ExpenseReportPeriod
    {
        $dates = preg_split('/\s+-\s+/', trim($value));
        if (!is_array($dates) || count($dates) !== 2) {
            throw new InvalidArgumentException('Invalid exact report date range.');
        }

        $zone = $timezone->toDateTimeZone();
        $start = $this->date(trim($dates[0]), $zone);
        $end = $this->date(trim($dates[1]), $zone);

        return new ExpenseReportPeriod(self::utcDate($start->format('Y-m-d')), self::utcDate($end->format('Y-m-d')));
    }

    private function monthDate(string $value): DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}$/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid report month.');
        }
        $month = DateTimeImmutable::createFromFormat('!Y-m', $value, new DateTimeZone('UTC'));
        if ($month === false || $month->format('Y-m') !== $value) {
            throw new InvalidArgumentException('Invalid report month.');
        }

        return $month;
    }

    private function date(string $value, DateTimeZone $timezone): DateTimeImmutable
    {
        $formats = ['Y-m-d', 'd.m.Y'];
        if (preg_match('/^\d{2}\.\d{2}$/', $value) === 1) {
            $formats = ['d.m.Y'];
            $value .= '.' . $this->clock->now()->setTimezone($timezone)->format('Y');
        }
        foreach ($formats as $format) {
            $date = DateTimeImmutable::createFromFormat('!' . $format, $value, $timezone);
            if ($date !== false && $date->format($format) === $value) {
                return $date;
            }
        }

        throw new InvalidArgumentException('Invalid exact report date.');
    }

    private static function utcDate(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}
