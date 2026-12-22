<?php

namespace App\Reporting\Domain\Service;

use App\Reporting\Domain\Calculation\ExpenseReportCalculationBuilder;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationInput;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationResult;

final readonly class ExpenseReportCalculator
{
    public function __construct(
        private ExpenseReportCategoryAllocator $categoryAllocator,
        private ExpenseReportTimeBucketFactory $timeBucketFactory,
    ) {}

    public function calculate(ExpenseReportCalculationInput $input): ExpenseReportCalculationResult
    {
        $builder = new ExpenseReportCalculationBuilder(
            $input->settings,
            $this->categoryAllocator,
            $this->timeBucketFactory,
        );
        foreach ($input->expenses as $expense) {
            $builder->addExpense($expense);
        }

        return $builder->build(count($input->expenses));
    }
}
