<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\CategoryId;
use App\Expense\Application\Draft\ExpenseDraft;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationTotals;
use App\Expense\Domain\Allocation\ExpenseAllocationTotalsCalculator;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;

final readonly class ExpenseSplitCalculator
{
    public function __construct(
        private ExpenseAllocationTotalsCalculator $totalsCalculator,
    ) {}

    public function totals(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ?int $excludedRow = null,
    ): ExpenseAllocationTotals {
        return $this->totalsCalculator->calculate(
            $draft->amount,
            $this->currency($context, $draft),
            $draft->categoryAllocations,
            $excludedRow,
        );
    }

    public function rowIndexForCategory(ExpenseDraft $draft, CategoryId $categoryId): ?int
    {
        foreach ($draft->categoryAllocations as $index => $allocation) {
            if ($allocation->categoryId->equals($categoryId)) {
                return $index;
            }
        }

        return null;
    }

    public function actionIndex(string $action, string $prefix): ?int
    {
        if (!str_starts_with($action, $prefix)) {
            return null;
        }
        $index = substr($action, strlen($prefix));

        return ctype_digit($index) ? (int) $index : null;
    }

    public function currency(TelegramFamilyMemberContext $context, ExpenseDraft $draft): string
    {
        return $draft->currency ?? $context->activeFamily->defaultExpenseCurrency;
    }
}
