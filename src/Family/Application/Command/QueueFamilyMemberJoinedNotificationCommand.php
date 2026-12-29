<?php

namespace App\Family\Application\Command;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;

final readonly class QueueFamilyMemberJoinedNotificationCommand
{
    public function __construct(
        public FamilyId $familyId,
        public UserId $joinedUserId,
        public UserId $recipientUserId,
        public string $eventId,
    ) {}
}
