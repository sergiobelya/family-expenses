<?php

namespace App\Expense\Application\Query;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;

final readonly class GetExpenseHistoryQuery
{
    public function __construct(
        public FamilyId $familyId,
        public UserId $requestedByUserId,
        public int $pageSize = 20,
        public ?string $cursorToken = null,
        public bool $includeTotalCount = false,
    ) {}
}
