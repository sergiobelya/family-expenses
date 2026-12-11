<?php

namespace App\Family\Application\Command;

use App\Core\Domain\ValueObject\FamilyId;

final readonly class CreateFamilyResult
{
    public function __construct(
        public FamilyId $familyId,
        public string $familyName,
    ) {}
}
