<?php

namespace App\Expense\Application\Command;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;

final readonly class FailExpenseSaveAttemptCommand
{
    public function __construct(
        public UserId $userId,
        public FamilyId $familyId,
        public string $idempotencyKey,
    ) {
    }
}
