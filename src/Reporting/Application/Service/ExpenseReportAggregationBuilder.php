<?php

namespace App\Reporting\Application\Service;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\StoreId;
use App\Reporting\Application\Aggregation\ExpenseReportCategoryShare;
use App\Reporting\Application\Aggregation\ExpenseReportTimeBucket;
use App\Reporting\Application\Projection\ExpenseReportAppliedConversion;
use App\Reporting\Application\Projection\ExpenseReportReadExpense;
use App\Reporting\Application\Query\AggregateExpenseReportQuery;
use App\Reporting\Application\Result\ExpenseReportAggregate;
use App\Reporting\Application\Result\ExpenseReportRateDetail;
use App\Reporting\Application\Result\ExpenseReportRow;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;

final class ExpenseReportAggregationBuilder
{
    /** @var numeric-string */
    private string $subtotal = '0';

    private int $unconvertedCount = 0;

    /** @var array<string, ExpenseReportRowAccumulator> */
    private array $rows = [];

    /** @var array<string, ExpenseReportRateDetail> */
    private array $rateDetails = [];

    public function __construct(
        private readonly AggregateExpenseReportQuery $query,
        private readonly ExpenseReportCategoryAllocator $categoryAllocator,
        private readonly ExpenseReportTimeBucketFactory $timeBucketFactory,
    ) {}

    public function addExpense(ExpenseReportReadExpense $expense): void
    {
        $amount = $this->convertedAmount($expense);
        $isConverted = $amount !== null;
        $this->updateSubtotal($amount);
        $this->addRateDetail($expense);
        $this->addBreakdownRows($expense, $amount ?? '0', $isConverted);
    }

    public function build(int $expenseCount): ExpenseReportAggregate
    {
        $rows = array_map(
            fn(ExpenseReportRowAccumulator $row): ExpenseReportRow => $row->toRow($this->query->reportingCurrency),
            array_values($this->rows),
        );
        usort($rows, $this->compareRows(...));

        return new ExpenseReportAggregate(
            $this->query->periodStart->format('Y-m-d'),
            $this->query->periodEnd->format('Y-m-d'),
            $this->query->reportingCurrency,
            $this->query->timeGrouping,
            $this->query->groupByStore,
            $this->query->groupByCategory,
            MoneyAmount::fromMinorUnitsAllowZero($this->subtotal, $this->query->reportingCurrency),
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
    private function addBreakdownRows(ExpenseReportReadExpense $expense, string $amount, bool $isConverted): void
    {
        if ($this->hasOnlyWholePeriodTotal()) {
            return;
        }

        $shares = $this->categoryShares($expense, $amount);
        $bucket = $this->timeBucketFactory->forExpense(
            $expense->purchaseDate,
            $this->query->timeGrouping,
            $this->query->periodStart->format('Y-m-d'),
            $this->query->periodEnd->format('Y-m-d'),
        );
        foreach ($shares as $share) {
            $this->addShareRow($expense, $bucket, $share, $isConverted);
        }
    }

    private function hasOnlyWholePeriodTotal(): bool
    {
        return $this->query->timeGrouping === ReportTimeGrouping::ENTIRE_PERIOD
            && !$this->query->groupByStore
            && !$this->query->groupByCategory;
    }

    /**
     * @param numeric-string $amount
     * @return list<ExpenseReportCategoryShare>
     */
    private function categoryShares(ExpenseReportReadExpense $expense, string $amount): array
    {
        if ($this->query->groupByCategory) {
            return $this->categoryAllocator->allocate($expense, $amount);
        }

        return [new ExpenseReportCategoryShare(null, null, $amount)];
    }

    private function addShareRow(
        ExpenseReportReadExpense $expense,
        ExpenseReportTimeBucket $bucket,
        ExpenseReportCategoryShare $share,
        bool $isConverted,
    ): void {
        $storeId = $this->query->groupByStore ? $expense->storeId : null;
        $storeName = $this->query->groupByStore ? $expense->storeName : null;
        $key = $this->rowKey($bucket->key, $storeId, $share->categoryId);
        $row = $this->rows[$key] ?? new ExpenseReportRowAccumulator(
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
    private function convertedAmount(ExpenseReportReadExpense $expense): ?string
    {
        if ($expense->currency->equals($this->query->reportingCurrency)) {
            return $expense->amountMinorUnits;
        }

        $conversion = $expense->appliedConversion;
        if (
            $conversion === null
            || !$conversion->sourceCurrency->equals($expense->currency)
            || !$conversion->targetCurrency->equals($this->query->reportingCurrency)
        ) {
            return null;
        }

        return $conversion->convertedAmountMinorUnits;
    }

    private function addRateDetail(ExpenseReportReadExpense $expense): void
    {
        $conversion = $expense->appliedConversion;
        if ($conversion === null || $expense->currency->equals($this->query->reportingCurrency)) {
            return;
        }

        if (
            !$conversion->sourceCurrency->equals($expense->currency)
            || !$conversion->targetCurrency->equals($this->query->reportingCurrency)
        ) {
            return;
        }

        $detail = $this->rateDetail($conversion);
        $this->rateDetails[$this->rateDetailKey($detail)] = $detail;
    }

    private function rateDetail(ExpenseReportAppliedConversion $conversion): ExpenseReportRateDetail
    {
        return new ExpenseReportRateDetail(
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
    }

    private function rateDetailKey(ExpenseReportRateDetail $detail): string
    {
        return implode("\0", [
            (string) $detail->sourceCurrency,
            (string) $detail->targetCurrency,
            $detail->rateUsed,
            $detail->rateDate?->format('Y-m-d') ?? '',
            $detail->provider ?? '',
            $detail->requestedProvider ?? '',
            $detail->providerFallbackUsed ? '1' : '0',
            $detail->basis->value,
            $detail->rateType,
        ]);
    }

    private function compareRows(ExpenseReportRow $left, ExpenseReportRow $right): int
    {
        return ($left->bucketStart ?? '') <=> ($right->bucketStart ?? '')
            ?: strcasecmp($left->storeName ?? '', $right->storeName ?? '')
            ?: strcasecmp($left->categoryName ?? '', $right->categoryName ?? '')
            ?: strcmp((string) $left->storeId, (string) $right->storeId)
            ?: strcmp((string) $left->categoryId, (string) $right->categoryId);
    }
}
