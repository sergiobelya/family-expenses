<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseReports;

use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportResultPaginator;
use PHPUnit\Framework\TestCase;

final class ExpenseReportResultPaginatorTest extends TestCase
{
    public function testPaginationPreservesRowOrderAndKeepsMessagesBelowTelegramLimit(): void
    {
        $rows = [str_repeat('a', 1700), str_repeat('b', 1700), str_repeat('c', 1700)];
        $pages = (new ExpenseReportResultPaginator())->paginate('Summary', 'Period · Amount', $rows);

        self::assertCount(3, $pages);
        self::assertSame($rows, array_merge(...$pages));
        foreach ($pages as $pageRows) {
            self::assertLessThan(4096, strlen("Summary\n\nPeriod · Amount\n" . implode("\n", $pageRows)));
        }
    }

    public function testPaginationReturnsSinglePageForAnEmptyBreakdown(): void
    {
        self::assertSame([[]], (new ExpenseReportResultPaginator())->paginate('Summary', '', []));
    }
}
