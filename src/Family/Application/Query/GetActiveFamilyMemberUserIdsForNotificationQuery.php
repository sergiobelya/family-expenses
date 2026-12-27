<?php

namespace App\Family\Application\Query;

use App\Core\Domain\ValueObject\FamilyId;

final readonly class GetActiveFamilyMemberUserIdsForNotificationQuery
{
    public function __construct(public FamilyId $familyId) {}
}
