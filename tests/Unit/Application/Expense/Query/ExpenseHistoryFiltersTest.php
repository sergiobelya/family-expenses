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
        $storeIds = [StoreId::generate(), StoreId::generate()];
        $categoryIds = [CategoryId::generate(), CategoryId::generate()];
        $dateFrom = new DateTimeImmutable('2026-11-01T00:00:00+01:00');
        $dateTo = new DateTimeImmutable('2026-11-30T23:59:59+01:00');
        $filters = new ExpenseHistoryFilters(
            storeIds: $storeIds,
            categoryIds: $categoryIds,
            purchaseDateFrom: $dateFrom,
            purchaseDateTo: $dateTo,
            amountFromMinorUnits: '100',
            amountToMinorUnits: '5000',
            currency: 'PLN',
        );

        self::assertSame($filters->fingerprint(), new ExpenseHistoryFilters(
            storeIds: $storeIds,
            categoryIds: $categoryIds,
            purchaseDateFrom: $dateFrom,
            purchaseDateTo: $dateTo,
            amountFromMinorUnits: '100',
            amountToMinorUnits: '5000',
            currency: 'PLN',
        )->fingerprint());
        self::assertNotSame(
            $filters->fingerprint(),
            new ExpenseHistoryFilters(
                storeIds: $storeIds,
                categoryIds: $categoryIds,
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
        self::assertSame(
            $filters->fingerprint(),
            (new ExpenseHistoryFilters(
                storeIds: array_reverse($storeIds),
                categoryIds: array_reverse($categoryIds),
                purchaseDateFrom: $dateFrom,
                purchaseDateTo: $dateTo,
                amountFromMinorUnits: '100',
                amountToMinorUnits: '5000',
                currency: 'PLN',
            ))->fingerprint(),
        );
    }
}
