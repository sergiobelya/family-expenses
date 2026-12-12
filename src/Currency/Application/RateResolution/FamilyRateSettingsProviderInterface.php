<?php

namespace App\Currency\Application\RateResolution;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;

interface FamilyRateSettingsProviderInterface
{
    public function findForUser(FamilyId $familyId, UserId $userId): ?FamilyRateSettings;
}
