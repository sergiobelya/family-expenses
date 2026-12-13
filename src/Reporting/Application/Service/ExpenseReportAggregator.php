<?php

namespace App\Reporting\Application\Service;

use App\Reporting\Application\Query\AggregateExpenseReportQuery;
use App\Reporting\Application\Query\ExpenseReportAggregate;
use App\Reporting\Application\Query\ExpenseReportReadExpense;

final readonly class ExpenseReportAggregator
{
    public function __construct(
        private ExpenseReportCategoryAllocator $categoryAllocator,
        private ExpenseReportTimeBucketFactory $timeBucketFactory,
    ) {}

    /**
     * @param list<ExpenseReportReadExpense> $expenses
     */
    public function aggregate(AggregateExpenseReportQuery $query, array $expenses): ExpenseReportAggregate
    {
        $builder = new ExpenseReportAggregationBuilder($query, $this->categoryAllocator, $this->timeBucketFactory);
        foreach ($expenses as $expense) {
            $builder->addExpense($expense);
        }

        return $builder->build(count($expenses));
    }
}
