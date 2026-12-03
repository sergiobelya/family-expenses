<?php

namespace App\Expense\Application\Query;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;

final readonly class GetExpenseCurrenciesByLastPurchaseQuery
{
    public function __construct(
        public FamilyId $familyId,
        public UserId $requestedByUserId,
        public string $locale,
    ) {}
}
