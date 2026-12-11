<?php

namespace App\Family\Application\Query;

use App\Core\Domain\ValueObject\FamilyId;

final readonly class JoinInvitationPreview
{
    public function __construct(
        public FamilyId $familyId,
        public string $familyName,
        public bool $alreadyMember,
    ) {}
}
