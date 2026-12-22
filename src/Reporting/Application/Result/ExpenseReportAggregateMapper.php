<?php

namespace App\Reporting\Application\Result;

use App\Reporting\Domain\Calculation\ExpenseReportCalculationRateDetail;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationResult;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationRow;

final readonly class ExpenseReportAggregateMapper
{
    public function map(ExpenseReportCalculationResult $result): ExpenseReportAggregate
    {
        return new ExpenseReportAggregate(
            $result->settings->period->startDate,
            $result->settings->period->endDate,
            $result->settings->reportingCurrency,
            $result->settings->timeGrouping,
            $result->settings->groupByStore,
            $result->settings->groupByCategory,
            $result->convertedSubtotal,
            $result->expenseCount,
            $result->unconvertedExpenseCount,
            array_map(
                static fn(ExpenseReportCalculationRow $row): ExpenseReportRow => new ExpenseReportRow(
                    $row->bucketStart,
                    $row->bucketEnd,
                    $row->storeId,
                    $row->storeName,
                    $row->categoryId,
                    $row->categoryName,
                    $row->amount,
                    $row->unconvertedExpenseCount,
                ),
                $result->rows,
            ),
            array_map(self::mapRateDetail(...), $result->rateDetails),
        );
    }

    private static function mapRateDetail(ExpenseReportCalculationRateDetail $detail): ExpenseReportRateDetail
    {
        /** @var numeric-string $rateUsed */
        $rateUsed = (string) $detail->rateUsed;

        return new ExpenseReportRateDetail(
            $detail->sourceCurrency,
            $detail->targetCurrency,
            $rateUsed,
            $detail->rateDate,
            $detail->provider,
            $detail->requestedProvider,
            $detail->providerFallbackUsed,
            $detail->basis,
            $detail->rateType->value,
        );
    }
}
