<?php

namespace App\Tests\Unit\Application\Expense\Query;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\StoreId;
use App\Expense\Application\Query\ExpenseHistoryFilters;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ExpenseHistoryFiltersTest extends TestCase
{
    public function testFingerprintIsDeterministicAndIncludesEveryFilter(): void
    {
        $storeId = StoreId::generate();
        $categoryId = CategoryId::generate();
        $dateFrom = new DateTimeImmutable('2026-11-01T00:00:00+01:00');
        $dateTo = new DateTimeImmutable('2026-11-30T23:59:59+01:00');
        $filters = new ExpenseHistoryFilters(
            storeId: $storeId,
            categoryId: $categoryId,
            purchaseDateFrom: $dateFrom,
            purchaseDateTo: $dateTo,
            amountFromMinorUnits: '100',
            amountToMinorUnits: '5000',
            currency: 'PLN',
        );

        self::assertSame($filters->fingerprint(), new ExpenseHistoryFilters(
            storeId: $storeId,
            categoryId: $categoryId,
            purchaseDateFrom: $dateFrom,
            purchaseDateTo: $dateTo,
            amountFromMinorUnits: '100',
            amountToMinorUnits: '5000',
            currency: 'PLN',
        )->fingerprint());
        self::assertNotSame(
            $filters->fingerprint(),
            new ExpenseHistoryFilters(
                storeId: $storeId,
                categoryId: $categoryId,
                purchaseDateFrom: $dateFrom,
                purchaseDateTo: $dateTo,
                amountFromMinorUnits: '101',
                amountToMinorUnits: '5000',
                currency: 'PLN',
            )->fingerprint(),
        );
        self::assertNotSame(
            new ExpenseHistoryFilters()->fingerprint(),
            $filters->fingerprint(),
        );
    }
}
