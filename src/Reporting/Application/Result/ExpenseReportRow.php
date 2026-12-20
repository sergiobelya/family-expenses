<?php

namespace App\Reporting\Application\Result;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\StoreId;

final readonly class ExpenseReportRow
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
    ) {}
}
