<?php

namespace App\Expense\Application\Draft;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;

interface ExpenseDraftRepositoryInterface
{
    public function find(UserId $userId, FamilyId $familyId): ?ExpenseDraft;

    public function save(ExpenseDraft $draft): void;

    public function remove(UserId $userId, FamilyId $familyId, ?int $expectedRevision = null): void;
}
