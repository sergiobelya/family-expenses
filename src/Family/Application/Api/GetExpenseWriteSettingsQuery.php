<?php

namespace App\Family\Application\Api;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;

final readonly class GetExpenseWriteSettingsQuery
{
    public function __construct(
        public FamilyId $familyId,
        public UserId $requestedByUserId,
    ) {}
}
