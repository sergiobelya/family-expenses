<?php

namespace App\Identity\Application\Query;

use App\Core\Domain\ValueObject\UserId;

final readonly class GetUserNotificationDetailsQuery
{
    public function __construct(public UserId $userId) {}
}
