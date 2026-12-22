<?php

namespace App\Tests\Unit\Reporting\Application\Service;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Query\AggregateExpenseReportQuery;
use App\Reporting\Application\Projection\ExpenseReportAllocation;
use App\Reporting\Application\Projection\ExpenseReportAppliedConversion;
use App\Reporting\Application\Projection\ExpenseReportReadExpense;
use App\Reporting\Application\Result\ExpenseReportAggregateMapper;
use App\Reporting\Application\Service\ExpenseReportAggregator;
use App\Reporting\Domain\Service\ExpenseReportCalculator;
use App\Reporting\Domain\Service\ExpenseReportCategoryAllocator;
use App\Reporting\Domain\Service\ExpenseReportTimeBucketFactory;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use App\Reporting\Domain\ValueObject\ReportRateBasis;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExpenseReportAggregator::class)]
final class ExpenseReportAggregatorTest extends TestCase
{
    public function testAggregatesOriginalAndAppliedConvertedAmountsWithIncompleteRows(): void
    {
        $familyId = FamilyId::generate();
        $storeId = StoreId::generate();
        $firstCategory = CategoryId::generate();
        $secondCategory = CategoryId::generate();
        $expenses = [
            $this->expense(
                '10.05',
                'USD',
                '2026-05-10',
                $storeId,
                'Market',
                [
                    $this->allocation($firstCategory, 'Alpha', '2.00'),
                    $this->allocation($secondCategory, 'Beta', '8.05'),
                ],
            ),
            $this->expense(
                '0.03',
                'EUR',
                '2026-05-11',
                $storeId,
                'Market',
                [$this->allocation($firstCategory, 'Alpha', '0.03')],
                $this->conversion('EUR', 'USD', '1', '1.5'),
            ),
            $this->expense(
                '5.00',
                'GBP',
                '2026-05-12',
                $storeId,
                'Market',
                [$this->allocation($secondCategory, 'Beta', '5.00')],
            ),
        ];
        $query = new AggregateExpenseReportQuery(
            $familyId,
            UserId::generate(),
            CurrencyCode::fromString('USD'),
            $this->date('2026-05-01'),
            $this->date('2026-05-31'),
            ReportTimeGrouping::MONTH,
            groupByStore: true,
            groupByCategory: true,
        );

        $report = $this->aggregator()->aggregate($query, $expenses);

        self::assertSame('10.06', $report->convertedSubtotal->toDecimalString());
        self::assertSame(3, $report->expenseCount);
        self::assertSame(1, $report->unconvertedExpenseCount);
        self::assertFalse($report->isComplete());
        self::assertCount(1, $report->rateDetails);
        self::assertSame(ReportRateBasis::SAVED, $report->rateDetails[0]->basis);
        self::assertCount(2, $report->rows);
        self::assertSame('2026-05-01', $report->rows[0]->bucketStart);
        self::assertSame('2026-05-31', $report->rows[0]->bucketEnd);
        self::assertSame('2.01', $report->rows[0]->amount->toDecimalString());
        self::assertSame('8.05', $report->rows[1]->amount->toDecimalString());
        self::assertSame(1, $report->rows[1]->unconvertedExpenseCount);
    }

    public function testUsesLargestRemainderAndStableCategoryIdTieBreak(): void
    {
        $lowCategory = CategoryId::fromString('00000000-0000-0000-0000-000000000001');
        $highCategory = CategoryId::fromString('00000000-0000-0000-0000-000000000002');
        $expense = $this->expense(
            '0.02',
            'EUR',
            '2026-05-10',
            StoreId::generate(),
            'Market',
            [
                $this->allocation($lowCategory, 'Alpha', '0.01'),
                $this->allocation($highCategory, 'Beta', '0.01'),
            ],
            $this->conversion('EUR', 'USD', '1', '0.5'),
        );
        $query = new AggregateExpenseReportQuery(
            FamilyId::generate(),
            UserId::generate(),
            CurrencyCode::fromString('USD'),
            $this->date('2026-05-01'),
            $this->date('2026-05-31'),
            ReportTimeGrouping::ENTIRE_PERIOD,
            groupByCategory: true,
        );

        $report = $this->aggregator()->aggregate($query, [$expense]);

        self::assertSame('0.01', $report->convertedSubtotal->toDecimalString());
        self::assertSame((string) $lowCategory, (string) $report->rows[0]->categoryId);
        self::assertSame('0.01', $report->rows[0]->amount->toDecimalString());
        self::assertSame('0', $report->rows[1]->amount->toDecimalString());
    }

    public function testClipsWeekBucketToSelectedPeriodBoundaries(): void
    {
        $expense = $this->expense(
            '1.00',
            'USD',
            '2026-06-04',
            StoreId::generate(),
            'Market',
            [$this->allocation(CategoryId::generate(), 'Food', '1.00')],
        );
        $query = new AggregateExpenseReportQuery(
            FamilyId::generate(),
            UserId::generate(),
            CurrencyCode::fromString('USD'),
            $this->date('2026-06-03'),
            $this->date('2026-06-05'),
            ReportTimeGrouping::WEEK,
        );

        $report = $this->aggregator()->aggregate($query, [$expense]);

        self::assertSame('2026-06-03', $report->rows[0]->bucketStart);
        self::assertSame('2026-06-05', $report->rows[0]->bucketEnd);
    }

    public function testWholePeriodWithoutBreakdownReturnsOnlyTheTotal(): void
    {
        $expense = $this->expense(
            '1.00',
            'USD',
            '2026-06-04',
            StoreId::generate(),
            'Market',
            [$this->allocation(CategoryId::generate(), 'Food', '1.00')],
        );
        $query = new AggregateExpenseReportQuery(
            FamilyId::generate(),
            UserId::generate(),
            CurrencyCode::fromString('USD'),
            $this->date('2026-06-01'),
            $this->date('2026-06-30'),
            ReportTimeGrouping::ENTIRE_PERIOD,
        );

        $report = $this->aggregator()->aggregate($query, [$expense]);

        self::assertSame('1', $report->convertedSubtotal->toDecimalString());
        self::assertSame([], $report->rows);
    }

    public function testGroupsByStoreWithoutCategory(): void
    {
        $categoryId = CategoryId::generate();
        $expenses = [
            $this->expense(
                '1.00',
                'USD',
                '2026-06-04',
                StoreId::generate(),
                'Market A',
                [$this->allocation($categoryId, 'Food', '1.00')],
            ),
            $this->expense(
                '2.00',
                'USD',
                '2026-06-04',
                StoreId::generate(),
                'Market B',
                [$this->allocation($categoryId, 'Food', '2.00')],
            ),
        ];
        $query = new AggregateExpenseReportQuery(
            FamilyId::generate(),
            UserId::generate(),
            CurrencyCode::fromString('USD'),
            $this->date('2026-06-01'),
            $this->date('2026-06-30'),
            ReportTimeGrouping::MONTH,
            groupByStore: true,
        );

        $report = $this->aggregator()->aggregate($query, $expenses);

        self::assertCount(2, $report->rows);
        self::assertNotNull($report->rows[0]->storeId);
        self::assertNotNull($report->rows[1]->storeId);
        self::assertNull($report->rows[0]->categoryId);
        self::assertNull($report->rows[1]->categoryId);
    }

    public function testGroupsByDay(): void
    {
        $storeId = StoreId::generate();
        $categoryId = CategoryId::generate();
        $expenses = [
            $this->expense(
                '1.00',
                'USD',
                '2026-06-04',
                $storeId,
                'Market',
                [$this->allocation($categoryId, 'Food', '1.00')],
            ),
            $this->expense(
                '2.00',
                'USD',
                '2026-06-05',
                $storeId,
                'Market',
                [$this->allocation($categoryId, 'Food', '2.00')],
            ),
        ];
        $query = new AggregateExpenseReportQuery(
            FamilyId::generate(),
            UserId::generate(),
            CurrencyCode::fromString('USD'),
            $this->date('2026-06-01'),
            $this->date('2026-06-30'),
            ReportTimeGrouping::DAY,
        );

        $report = $this->aggregator()->aggregate($query, $expenses);

        self::assertCount(2, $report->rows);
        self::assertSame('2026-06-04', $report->rows[0]->bucketStart);
        self::assertSame('2026-06-05', $report->rows[1]->bucketStart);
    }

    public function testAggregatesReportOnlyManualConversionWithItsBasis(): void
    {
        $expense = $this->expense(
            '2.00',
            'EUR',
            '2026-06-04',
            StoreId::generate(),
            'Market',
            [$this->allocation(CategoryId::generate(), 'Food', '2.00')],
            $this->conversion('EUR', 'USD', '300', '1.5', ReportRateBasis::MANUAL_OVERRIDE),
        );
        $query = new AggregateExpenseReportQuery(
            FamilyId::generate(),
            UserId::generate(),
            CurrencyCode::fromString('USD'),
            $this->date('2026-06-01'),
            $this->date('2026-06-30'),
            ReportTimeGrouping::ENTIRE_PERIOD,
            groupByCategory: true,
        );

        $report = $this->aggregator()->aggregate($query, [$expense]);

        self::assertSame('3', $report->convertedSubtotal->toDecimalString());
        self::assertSame(ReportRateBasis::MANUAL_OVERRIDE, $report->rateDetails[0]->basis);
    }

    /**
     * @param list<ExpenseReportAllocation> $allocations
     */
    private function expense(
        string $amount,
        string $currency,
        string $purchaseDate,
        StoreId $storeId,
        string $storeName,
        array $allocations,
        ?ExpenseReportAppliedConversion $conversion = null,
    ): ExpenseReportReadExpense {
        $currencyCode = CurrencyCode::fromString($currency);

        return new ExpenseReportReadExpense(
            ExpenseId::generate(),
            $purchaseDate,
            $storeId,
            $storeName,
            MoneyAmount::fromDecimal($amount, $currencyCode)->getMinorUnits(),
            $currencyCode,
            $allocations,
            $conversion,
        );
    }

    private function allocation(CategoryId $categoryId, string $categoryName, string $amount): ExpenseReportAllocation
    {
        return new ExpenseReportAllocation(
            $categoryId,
            $categoryName,
            MoneyAmount::fromDecimal($amount, CurrencyCode::fromString('EUR'))->getMinorUnits(),
        );
    }

    /**
     * @param numeric-string $convertedAmount
     * @param numeric-string $rate
     */
    private function conversion(
        string $source,
        string $target,
        string $convertedAmount,
        string $rate,
        ReportRateBasis $basis = ReportRateBasis::SAVED,
    ): ExpenseReportAppliedConversion {
        return new ExpenseReportAppliedConversion(
            CurrencyCode::fromString($source),
            CurrencyCode::fromString($target),
            $convertedAmount,
            $rate,
            $this->date('2026-05-09'),
            null,
            null,
            false,
            $basis,
            'manual',
        );
    }

    private function date(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    private function aggregator(): ExpenseReportAggregator
    {
        return new ExpenseReportAggregator(new ExpenseReportCalculator(
            new ExpenseReportCategoryAllocator(),
            new ExpenseReportTimeBucketFactory(),
        ), new ExpenseReportAggregateMapper());
    }
}
