<?php

namespace App\Tests\Unit\Reporting\Domain\Service;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\StoreId;
use App\Reporting\Domain\Calculation\ExpenseReportAppliedConversion;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationAllocation;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationExpense;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationInput;
use App\Reporting\Domain\Service\ExpenseReportCalculator;
use App\Reporting\Domain\Service\ExpenseReportCategoryAllocator;
use App\Reporting\Domain\Service\ExpenseReportTimeBucketFactory;
use App\Reporting\Domain\ValueObject\ExpenseReportCalculationSettings;
use App\Reporting\Domain\ValueObject\ExpenseReportPeriod;
use App\Reporting\Domain\ValueObject\ExpenseReportRateType;
use App\Reporting\Domain\ValueObject\ReportRateBasis;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(ExpenseReportCalculator::class)]
final class ExpenseReportCalculatorTest extends TestCase
{
    public function testAllocatesConvertedMinorUnitsExactlyAndClipsWeekBucketToReportPeriod(): void
    {
        $eur = CurrencyCode::fromString('EUR');
        $pln = CurrencyCode::fromString('PLN');
        $categories = [
            CategoryId::fromString(Uuid::v7()->toRfc4122()),
            CategoryId::fromString(Uuid::v7()->toRfc4122()),
            CategoryId::fromString(Uuid::v7()->toRfc4122()),
        ];
        usort($categories, static fn(CategoryId $left, CategoryId $right): int => strcmp(
            (string) $left,
            (string) $right,
        ));
        $settings = new ExpenseReportCalculationSettings(
            new ExpenseReportPeriod('2026-04-07', '2026-04-15'),
            $pln,
            ReportTimeGrouping::WEEK,
            false,
            true,
        );
        $expense = new ExpenseReportCalculationExpense(
            ExpenseId::fromString(Uuid::v7()->toRfc4122()),
            '2026-04-08',
            StoreId::fromString(Uuid::v7()->toRfc4122()),
            'Store',
            MoneyAmount::fromMinorUnits('100', $eur),
            [
                new ExpenseReportCalculationAllocation($categories[0], 'A', MoneyAmount::fromMinorUnits('34', $eur)),
                new ExpenseReportCalculationAllocation($categories[1], 'B', MoneyAmount::fromMinorUnits('33', $eur)),
                new ExpenseReportCalculationAllocation($categories[2], 'C', MoneyAmount::fromMinorUnits('33', $eur)),
            ],
            new ExpenseReportAppliedConversion(
                $eur,
                $pln,
                MoneyAmount::fromMinorUnits('101', $pln),
                ExchangeRateValue::fromString('1.01'),
                new DateTimeImmutable('2026-04-08', new DateTimeZone('UTC')),
                'frankfurter',
                'ECB',
                false,
                ReportRateBasis::SAVED,
                ExpenseReportRateType::AUTOMATIC,
            ),
        );

        $result = $this->calculator()->calculate(new ExpenseReportCalculationInput($settings, [$expense]));

        self::assertSame('101', $result->convertedSubtotal->getMinorUnits());
        self::assertCount(3, $result->rows);
        self::assertSame(
            ['35', '33', '33'],
            array_map(static fn($row): string => $row->amount->getMinorUnits(), $result->rows),
        );
        self::assertSame('2026-04-07', $result->rows[0]->bucketStart);
        self::assertSame('2026-04-12', $result->rows[0]->bucketEnd);
        self::assertCount(1, $result->rateDetails);
    }

    private function calculator(): ExpenseReportCalculator
    {
        return new ExpenseReportCalculator(
            new ExpenseReportCategoryAllocator(),
            new ExpenseReportTimeBucketFactory(),
        );
    }
}
