<?php

namespace App\Reporting\Application\Service;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\StoreId;
use App\Reporting\Application\Result\ExpenseReportRow;

final class ExpenseReportRowAccumulator
{
    /** @var numeric-string */
    private string $amountMinorUnits = '0';

    private int $unconvertedExpenseCount = 0;

    public function __construct(
        public readonly ?string $bucketStart,
        public readonly ?string $bucketEnd,
        public readonly ?StoreId $storeId,
        public readonly ?string $storeName,
        public readonly ?CategoryId $categoryId,
        public readonly ?string $categoryName,
    ) {}

    /**
     * @param numeric-string $amountMinorUnits
     */
    public function add(string $amountMinorUnits, bool $isConverted): void
    {
        $this->amountMinorUnits = bcadd($this->amountMinorUnits, $amountMinorUnits, 0);
        if (!$isConverted) {
            ++$this->unconvertedExpenseCount;
        }
    }

    public function toRow(CurrencyCode $currency): ExpenseReportRow
    {
        return new ExpenseReportRow(
            $this->bucketStart,
            $this->bucketEnd,
            $this->storeId,
            $this->storeName,
            $this->categoryId,
            $this->categoryName,
            MoneyAmount::fromMinorUnitsAllowZero($this->amountMinorUnits, $currency),
            $this->unconvertedExpenseCount,
        );
    }

}
