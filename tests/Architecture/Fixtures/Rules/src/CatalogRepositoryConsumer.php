<?php

namespace App\Presentation\Fixture;

use App\Catalog\Domain\Repository\StoreCatalogRepositoryInterface;

final class CatalogRepositoryConsumerFixture
{
    public function __construct(private StoreCatalogRepositoryInterface $repository) {}

    public function repository(): StoreCatalogRepositoryInterface
    {
        return $this->repository;
    }
}
