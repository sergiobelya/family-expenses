<?php

namespace App\Reporting\Application\Service;

use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Reporting\Application\Projection\ExpenseReportAppliedConversion as ExpenseReportAppliedConversionProjection;
use App\Reporting\Application\Projection\ExpenseReportReadExpense;
use App\Reporting\Application\Query\AggregateExpenseReportQuery;
use App\Reporting\Application\Result\ExpenseReportAggregateMapper;
use App\Reporting\Application\Result\ExpenseReportAggregate;
use App\Reporting\Domain\Calculation\ExpenseReportAppliedConversion;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationAllocation;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationExpense;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationInput;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationResult;
use App\Reporting\Domain\Service\ExpenseReportCalculator;
use App\Reporting\Domain\ValueObject\ExpenseReportCalculationSettings;
use App\Reporting\Domain\ValueObject\ExpenseReportPeriod;
use App\Reporting\Domain\ValueObject\ExpenseReportRateType;

final readonly class ExpenseReportAggregator
{
    public function __construct(
        private ExpenseReportCalculator $calculator,
        private ExpenseReportAggregateMapper $aggregateMapper,
    ) {}

    /**
     * @param list<ExpenseReportReadExpense> $expenses
     */
    public function aggregate(AggregateExpenseReportQuery $query, array $expenses): ExpenseReportAggregate
    {
        return $this->aggregateMapper->map($this->calculate($query, $expenses));
    }

    /**
     * @param list<ExpenseReportReadExpense> $expenses
     */
    public function calculate(
        AggregateExpenseReportQuery $query,
        array $expenses,
    ): ExpenseReportCalculationResult {
        $settings = new ExpenseReportCalculationSettings(
            ExpenseReportPeriod::fromDateTimes($query->periodStart, $query->periodEnd),
            $query->reportingCurrency,
            $query->timeGrouping,
            $query->groupByStore,
            $query->groupByCategory,
        );
        $input = new ExpenseReportCalculationInput(
            $settings,
            array_map($this->toCalculationExpense(...), $expenses),
        );
        return $this->calculator->calculate($input);
    }

    private function toCalculationExpense(ExpenseReportReadExpense $expense): ExpenseReportCalculationExpense
    {
        $allocations = array_map(
            static fn($allocation): ExpenseReportCalculationAllocation => new ExpenseReportCalculationAllocation(
                $allocation->categoryId,
                $allocation->categoryName,
                MoneyAmount::fromMinorUnitsAllowZero($allocation->amountMinorUnits, $expense->currency),
            ),
            $expense->allocations,
        );

        return new ExpenseReportCalculationExpense(
            $expense->expenseId,
            $expense->purchaseDate,
            $expense->storeId,
            $expense->storeName,
            MoneyAmount::fromMinorUnits($expense->amountMinorUnits, $expense->currency),
            $allocations,
            $expense->appliedConversion === null
                ? null
                : $this->toCalculationConversion($expense->appliedConversion),
        );
    }

    private function toCalculationConversion(
        ExpenseReportAppliedConversionProjection $conversion,
    ): ExpenseReportAppliedConversion {
        return new ExpenseReportAppliedConversion(
            $conversion->sourceCurrency,
            $conversion->targetCurrency,
            MoneyAmount::fromMinorUnitsAllowZero($conversion->convertedAmountMinorUnits, $conversion->targetCurrency),
            ExchangeRateValue::fromString($conversion->rateUsed),
            $conversion->rateDate,
            $conversion->provider,
            $conversion->requestedProvider,
            $conversion->providerFallbackUsed,
            $conversion->basis,
            ExpenseReportRateType::from($conversion->rateType),
        );
    }

}
