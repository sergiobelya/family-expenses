<?php

namespace App\Family\Application;

use App\Family\Infrastructure\Repository\FamilyRepository;

final class InfrastructureConsumerFixture
{
    public function __construct(private FamilyRepository $repository) {}

    public function repository(): FamilyRepository
    {
        return $this->repository;
    }
}
