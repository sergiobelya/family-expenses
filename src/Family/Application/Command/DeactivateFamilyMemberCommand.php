<?php

namespace App\Family\Application\Command;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\FamilyMemberId;
use App\Core\Domain\ValueObject\UserId;

final readonly class DeactivateFamilyMemberCommand
{
    public function __construct(
        public FamilyId $familyId,
        public FamilyMemberId $memberId,
        public UserId $deactivatedByUserId,
    ) {}
}
