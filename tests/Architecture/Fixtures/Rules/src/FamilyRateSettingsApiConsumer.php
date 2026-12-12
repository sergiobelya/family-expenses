<?php

namespace App\Currency\Infrastructure\Family;

use App\Family\Application\Api\GetFamilyRateSettingsQuery;
use App\Family\Domain\Entity\Family;

final class FamilyRateSettingsApiConsumerFixture
{
    /**
     * @return array{GetFamilyRateSettingsQuery, Family}
     */
    public function dependencies(
        GetFamilyRateSettingsQuery $query,
        Family $family,
    ): array {
        return [$query, $family];
    }
}
