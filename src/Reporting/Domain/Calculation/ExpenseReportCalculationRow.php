<?php

namespace App\Reporting\Domain\Calculation;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\StoreId;
use App\Reporting\Domain\Exception\ExpenseReportError;
use App\Reporting\Domain\Exception\InvalidExpenseReportException;

final readonly class ExpenseReportCalculationRow
{
    public function __construct(
        public ?string $bucketStart,
        public ?string $bucketEnd,
        public ?StoreId $storeId,
        public ?string $storeName,
        public ?CategoryId $categoryId,
        public ?string $categoryName,
        public MoneyAmount $amount,
        public int $unconvertedExpenseCount,
    ) {
        if (
            $unconvertedExpenseCount < 0
            || ($storeId === null) !== ($storeName === null)
            || ($categoryId === null) !== ($categoryName === null)
        ) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_RESULT);
        }
    }
}
