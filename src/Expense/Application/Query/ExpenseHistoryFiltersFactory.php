<?php

namespace App\Expense\Application\Query;

use App\Core\Domain\ValueObject\CurrencyCode;

final readonly class ExpenseHistoryFiltersFactory
{
    public function create(SearchExpensesQuery $query): ExpenseHistoryFilters
    {
        return new ExpenseHistoryFilters(
            storeId: $query->storeId,
            categoryId: $query->categoryId,
            purchaseDateFrom: $query->purchaseDateFrom,
            purchaseDateTo: $query->purchaseDateTo,
            amountFromMinorUnits: $query->amountFromMinorUnits,
            amountToMinorUnits: $query->amountToMinorUnits,
            currency: $query->currency === null ? null : CurrencyCode::fromString($query->currency)->value,
        );
    }
}
