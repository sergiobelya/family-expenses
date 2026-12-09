<?php

namespace App\Expense\Application\Query;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;

final readonly class GetExpenseDetailsQuery
{
    public function __construct(
        public ExpenseId $expenseId,
        public FamilyId $familyId,
        public UserId $requestedByUserId,
        public CurrencyCode $reportingCurrency,
    ) {}
}
