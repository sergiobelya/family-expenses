<?php

namespace App\Family\Application\Command;

use App\Core\Domain\ValueObject\UserId;

final readonly class DeactivateFamilyMemberResult
{
    public function __construct(public UserId $deactivatedUserId) {}
}
