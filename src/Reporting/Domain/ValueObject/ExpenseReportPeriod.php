<?php

namespace App\Reporting\Domain\ValueObject;

use App\Reporting\Domain\Exception\ExpenseReportError;
use App\Reporting\Domain\Exception\InvalidExpenseReportException;
use DateTimeImmutable;
use DateTimeZone;

final readonly class ExpenseReportPeriod
{
    public function __construct(
        public string $startDate,
        public string $endDate,
    ) {
        if (!self::isDate($startDate) || !self::isDate($endDate) || $startDate > $endDate) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_PERIOD);
        }
    }

    public static function fromDateTimes(DateTimeImmutable $start, DateTimeImmutable $end): self
    {
        return new self($start->format('Y-m-d'), $end->format('Y-m-d'));
    }

    public function contains(string $date): bool
    {
        return self::isDate($date) && $date >= $this->startDate && $date <= $this->endDate;
    }

    public function equals(self $other): bool
    {
        return $this->startDate === $other->startDate && $this->endDate === $other->endDate;
    }

    private static function isDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

        return $date !== false && $date->format('Y-m-d') === $value;
    }
}
