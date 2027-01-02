<?php

namespace App\Expense\Application\Family;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;

interface ExpenseFamilyWriteSettingsProviderInterface
{
    public function findForUser(FamilyId $familyId, UserId $userId): ?ExpenseFamilyWriteSettings;
}
