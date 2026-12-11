<?php

namespace App\Family\Application\Query;

use App\Core\Domain\ValueObject\UserId;

final readonly class GetUserFamilySummariesQuery
{
    public function __construct(public UserId $userId) {}
}
