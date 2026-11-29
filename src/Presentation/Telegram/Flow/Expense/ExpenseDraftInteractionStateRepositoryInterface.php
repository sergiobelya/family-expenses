<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\Draft\ExpenseDraft;

interface ExpenseDraftInteractionStateRepositoryInterface
{
    public function findInteractionState(UserId $userId, FamilyId $familyId): ?ExpenseDraftInteractionState;

    public function saveInteractionState(ExpenseDraft $draft, ExpenseDraftInteractionState $state): void;
}
