<?php

namespace App\Family\Application\Query;

use App\Core\Domain\ValueObject\UserId;

final readonly class GetJoinInvitationPreviewQuery
{
    public function __construct(
        public string $token,
        public UserId $userId,
    ) {}
}
