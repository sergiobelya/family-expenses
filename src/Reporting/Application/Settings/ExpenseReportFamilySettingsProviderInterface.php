<?php

namespace App\Reporting\Application\Settings;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;

interface ExpenseReportFamilySettingsProviderInterface
{
    public function findForUser(FamilyId $familyId, UserId $userId): ?ExpenseReportFamilySettings;
}
