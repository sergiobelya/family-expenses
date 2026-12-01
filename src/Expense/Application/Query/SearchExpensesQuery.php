<?php

namespace App\Expense\Application\Query;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\UserId;
use DateTimeImmutable;

final readonly class SearchExpensesQuery
{
    public function __construct(
        public FamilyId $familyId,
        public UserId $requestedByUserId,
        public int $pageSize = 20,
        public ?string $cursorToken = null,
        public bool $includeTotalCount = false,
        public ?StoreId $storeId = null,
        public ?CategoryId $categoryId = null,
        public ?DateTimeImmutable $purchaseDateFrom = null,
        public ?DateTimeImmutable $purchaseDateTo = null,
        public ?string $amountFromMinorUnits = null,
        public ?string $amountToMinorUnits = null,
        public ?string $currency = null,
    ) {}

}
