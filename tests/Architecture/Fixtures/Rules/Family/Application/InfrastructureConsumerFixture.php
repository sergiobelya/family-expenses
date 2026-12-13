<?php

namespace App\Tests\Architecture\Fixtures\Rules\Family\Application;

use App\Tests\Architecture\Fixtures\Rules\Family\Infrastructure\Repository\FamilyRepository;

final class InfrastructureConsumerFixture
{
    public function __construct(private FamilyRepository $repository) {}

    public function repository(): FamilyRepository
    {
        return $this->repository;
    }
}
