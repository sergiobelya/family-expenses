<?php

namespace App\Family\Application\Query;

use App\Core\Domain\ValueObject\UserId;
use App\Family\Domain\Entity\FamilyMember;
use DateTimeImmutable;

final readonly class FamilyMemberView
{
    public function __construct(
        public UserId $userId,
        public DateTimeImmutable $joinedAt,
    ) {}

    public static function fromMember(FamilyMember $member): self
    {
        return new self($member->getUserId(), $member->getJoinedAt());
    }
}
