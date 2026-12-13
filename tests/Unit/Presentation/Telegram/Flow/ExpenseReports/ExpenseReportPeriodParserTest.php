<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Domain\ValueObject\Timezone;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportPeriodParser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class ExpenseReportPeriodParserTest extends TestCase
{
    private ExpenseReportPeriodParser $parser;

    #[\Override]
    protected function setUp(): void
    {
        $this->parser = new ExpenseReportPeriodParser(new MockClock('2026-03-01T00:30:00+00:00'));
    }

    public function testCurrentMonthUsesFamilyTimezone(): void
    {
        $period = $this->parser->currentMonth(Timezone::fromString('America/Los_Angeles'));

        self::assertSame('2026-02-01', $period->start->format('Y-m-d'));
        self::assertSame('2026-02-28', $period->end->format('Y-m-d'));
    }

    public function testParsesMonthAndInclusiveMonthRange(): void
    {
        $month = $this->parser->parseMonth('2026-02');
        $range = $this->parser->parseMonthRange('2025-12 to 2026-02');

        self::assertSame(['2026-02-01', '2026-02-28'], [$month->start->format('Y-m-d'), $month->end->format('Y-m-d')]);
        self::assertSame(['2025-12-01', '2026-02-28'], [$range->start->format('Y-m-d'), $range->end->format('Y-m-d')]);
    }

    public function testParsesExactDatesWithoutApplyingExpenseDateFutureLimit(): void
    {
        $period = $this->parser->parseExactDates('28.02.2027 - 2027-03-01', Timezone::fromString('Europe/Warsaw'));

        self::assertSame(['2027-02-28', '2027-03-01'], [$period->start->format('Y-m-d'), $period->end->format('Y-m-d')]);
        self::assertSame('UTC', $period->start->getTimezone()->getName());
    }

    public function testRejectsInvalidMonth(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->parser->parseMonth('2026-13');
    }

    public function testRejectsReversedDateRange(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->parser->parseExactDates(
            '2026-04-02 - 2026-04-01',
            Timezone::fromString('Europe/Warsaw'),
        );
    }
}
