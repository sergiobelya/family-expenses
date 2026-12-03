<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseHistory;

use App\Presentation\Telegram\Flow\Expense\DateParser;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryDateRangeParser;
use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExpenseHistoryDateRangeParser::class)]
final class ExpenseHistoryDateRangeParserTest extends TestCase
{
    public function testSingleDateIncludesTheWholeDayInFamilyTimezone(): void
    {
        $timezone = new DateTimeZone('Europe/Warsaw');
        $result = (new ExpenseHistoryDateRangeParser(new DateParser()))->parse('2024-06-05', $timezone);

        self::assertNotNull($result->range);
        self::assertSame('2024-06-05 00:00:00.000000', $result->range->from->format('Y-m-d H:i:s.u'));
        self::assertSame('2024-06-05 23:59:59.999999', $result->range->to->format('Y-m-d H:i:s.u'));
        self::assertSame('Europe/Warsaw', $result->range->from->getTimezone()->getName());
    }

    public function testRangeAcceptsInclusiveDateBounds(): void
    {
        $timezone = new DateTimeZone('UTC');
        $result = (new ExpenseHistoryDateRangeParser(new DateParser()))
            ->parse('05.06.2024 - 07.06.2024', $timezone);

        self::assertNotNull($result->range);
        self::assertSame('2024-06-05', $result->range->from->format('Y-m-d'));
        self::assertSame('2024-06-07 23:59:59.999999', $result->range->to->format('Y-m-d H:i:s.u'));
    }

    public function testReversedRangeReturnsValidationError(): void
    {
        $result = (new ExpenseHistoryDateRangeParser(new DateParser()))
            ->parse('2024-06-07 - 2024-06-05', new DateTimeZone('UTC'));

        self::assertNull($result->range);
        self::assertSame('expense.history.date_range_invalid', $result->errorKey);
    }
}
