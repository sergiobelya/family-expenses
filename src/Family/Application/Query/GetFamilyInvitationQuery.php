<?php

namespace App\Family\Application\Query;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\InvitationId;
use App\Core\Domain\ValueObject\UserId;

final readonly class GetFamilyInvitationQuery
{
    public function __construct(
        public FamilyId $familyId,
        public InvitationId $invitationId,
        public UserId $requestedByUserId,
    ) {}
}
