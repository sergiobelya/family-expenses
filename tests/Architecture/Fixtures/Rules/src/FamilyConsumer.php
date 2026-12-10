<?php

namespace App\Expense\Application;

use App\Family\Domain\Entity\Family;

final class FamilyConsumerFixture
{
    public function __construct(private Family $family) {}

    public function family(): Family
    {
        return $this->family;
    }
}
