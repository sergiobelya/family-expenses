<?php

namespace App\Reporting\Domain\Calculation;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\StoreId;
use App\Reporting\Domain\Service\ExpenseReportCategoryAllocator;
use App\Reporting\Domain\Service\ExpenseReportTimeBucketFactory;
use App\Reporting\Domain\ValueObject\ExpenseReportCalculationSettings;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;

final class ExpenseReportCalculationBuilder
{
    /** @var numeric-string */
    private string $subtotal = '0';

    private int $unconvertedCount = 0;

    /** @var array<string, ExpenseReportCalculationRowAccumulator> */
    private array $rows = [];

    /** @var array<string, ExpenseReportCalculationRateDetail> */
    private array $rateDetails = [];

    public function __construct(
        private readonly ExpenseReportCalculationSettings $settings,
        private readonly ExpenseReportCategoryAllocator $categoryAllocator,
        private readonly ExpenseReportTimeBucketFactory $timeBucketFactory,
    ) {}

    public function addExpense(ExpenseReportCalculationExpense $expense): void
    {
        $amount = $this->convertedAmount($expense);
        $isConverted = $amount !== null;
        $this->updateSubtotal($amount);
        $this->addRateDetail($expense);
        $this->addBreakdownRows($expense, $amount ?? '0', $isConverted);
    }

    public function build(int $expenseCount): ExpenseReportCalculationResult
    {
        $rows = array_map(
            fn(ExpenseReportCalculationRowAccumulator $row): ExpenseReportCalculationRow => $row->toRow(
                $this->settings->reportingCurrency,
            ),
            array_values($this->rows),
        );
        usort($rows, $this->compareRows(...));

        return new ExpenseReportCalculationResult(
            $this->settings,
            MoneyAmount::fromMinorUnitsAllowZero($this->subtotal, $this->settings->reportingCurrency),
            $expenseCount,
            $this->unconvertedCount,
            $rows,
            array_values($this->rateDetails),
        );
    }

    /**
     * @param numeric-string|null $amount
     */
    private function updateSubtotal(?string $amount): void
    {
        if ($amount === null) {
            ++$this->unconvertedCount;
            return;
        }

        $this->subtotal = bcadd($this->subtotal, $amount, 0);
    }

    /**
     * @param numeric-string $amount
     */
    private function addBreakdownRows(ExpenseReportCalculationExpense $expense, string $amount, bool $isConverted): void
    {
        if ($this->hasOnlyWholePeriodTotal()) {
            return;
        }

        $shares = $this->categoryShares($expense, $amount);
        $bucket = $this->timeBucketFactory->forExpense(
            $expense->purchaseDate,
            $this->settings->timeGrouping,
            $this->settings->period,
        );
        foreach ($shares as $share) {
            $this->addShareRow($expense, $bucket, $share, $isConverted);
        }
    }

    private function hasOnlyWholePeriodTotal(): bool
    {
        return $this->settings->timeGrouping === ReportTimeGrouping::ENTIRE_PERIOD
            && !$this->settings->groupByStore
            && !$this->settings->groupByCategory;
    }

    /**
     * @param numeric-string $amount
     * @return list<ExpenseReportCategoryShare>
     */
    private function categoryShares(ExpenseReportCalculationExpense $expense, string $amount): array
    {
        if ($this->settings->groupByCategory) {
            return $this->categoryAllocator->allocate($expense, $amount);
        }

        return [new ExpenseReportCategoryShare(null, null, $amount)];
    }

    private function addShareRow(
        ExpenseReportCalculationExpense $expense,
        ExpenseReportTimeBucket $bucket,
        ExpenseReportCategoryShare $share,
        bool $isConverted,
    ): void {
        $storeId = $this->settings->groupByStore ? $expense->storeId : null;
        $storeName = $this->settings->groupByStore ? $expense->storeName : null;
        $key = $this->rowKey($bucket->key, $storeId, $share->categoryId);
        $row = $this->rows[$key] ?? new ExpenseReportCalculationRowAccumulator(
            $bucket->startDate,
            $bucket->endDate,
            $storeId,
            $storeName,
            $share->categoryId,
            $share->categoryName,
        );
        $row->add($share->amountMinorUnits, $isConverted);
        $this->rows[$key] = $row;
    }

    private function rowKey(string $bucketKey, ?StoreId $storeId, ?CategoryId $categoryId): string
    {
        return implode('|', [
            $bucketKey,
            $storeId === null ? '' : (string) $storeId,
            $categoryId === null ? '' : (string) $categoryId,
        ]);
    }

    /**
     * @return numeric-string|null
     */
    private function convertedAmount(ExpenseReportCalculationExpense $expense): ?string
    {
        if ($expense->amount->getCurrency()->equals($this->settings->reportingCurrency)) {
            return $expense->amount->getMinorUnits();
        }

        $conversion = $expense->appliedConversion;
        if (
            $conversion === null
            || !$conversion->sourceCurrency->equals($expense->amount->getCurrency())
            || !$conversion->targetCurrency->equals($this->settings->reportingCurrency)
        ) {
            return null;
        }

        return $conversion->convertedAmount->getMinorUnits();
    }

    private function addRateDetail(ExpenseReportCalculationExpense $expense): void
    {
        $conversion = $expense->appliedConversion;
        if (
            $conversion === null
            || $expense->amount->getCurrency()->equals($this->settings->reportingCurrency)
            || !$conversion->sourceCurrency->equals($expense->amount->getCurrency())
            || !$conversion->targetCurrency->equals($this->settings->reportingCurrency)
        ) {
            return;
        }

        $detail = new ExpenseReportCalculationRateDetail(
            $conversion->sourceCurrency,
            $conversion->targetCurrency,
            $conversion->rateUsed,
            $conversion->rateDate,
            $conversion->provider,
            $conversion->requestedProvider,
            $conversion->providerFallbackUsed,
            $conversion->basis,
            $conversion->rateType,
        );
        $this->rateDetails[$this->rateDetailKey($detail)] = $detail;
    }

    private function rateDetailKey(ExpenseReportCalculationRateDetail $detail): string
    {
        return implode("\0", [
            (string) $detail->sourceCurrency,
            (string) $detail->targetCurrency,
            (string) $detail->rateUsed,
            $detail->rateDate?->format('Y-m-d') ?? '',
            $detail->provider ?? '',
            $detail->requestedProvider ?? '',
            $detail->providerFallbackUsed ? '1' : '0',
            $detail->basis->value,
            $detail->rateType->value,
        ]);
    }

    private function compareRows(ExpenseReportCalculationRow $left, ExpenseReportCalculationRow $right): int
    {
        return ($left->bucketStart ?? '') <=> ($right->bucketStart ?? '')
            ?: strcasecmp($left->storeName ?? '', $right->storeName ?? '')
            ?: strcasecmp($left->categoryName ?? '', $right->categoryName ?? '')
            ?: strcmp((string) $left->storeId, (string) $right->storeId)
            ?: strcmp((string) $left->categoryId, (string) $right->categoryId);
    }
}
