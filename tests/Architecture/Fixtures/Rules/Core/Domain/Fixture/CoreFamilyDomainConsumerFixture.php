<?php

namespace App\Tests\Architecture\Fixtures\Rules\Core\Domain\Fixture;

use App\Family\Domain\Entity\Family;

final class CoreFamilyDomainConsumerFixture
{
    public function __construct(private Family $family) {}

    public function family(): Family
    {
        return $this->family;
    }
}
