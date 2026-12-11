<?php

namespace App\Family\Application\Query;

use App\Core\Domain\ValueObject\FamilyId;
use App\Family\Domain\Entity\Family;

final readonly class FamilySummaryView
{
    public function __construct(
        public FamilyId $familyId,
        public string $name,
    ) {}

    public static function fromFamily(Family $family): self
    {
        return new self($family->getId(), (string) $family->getName());
    }
}
