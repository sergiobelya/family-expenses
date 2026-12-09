<?php

namespace App\Family\Infrastructure\Persistence\Doctrine\Repository;

use App\Family\Domain\Entity\Family;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\CurrencyCode;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;

final readonly class FamilyRepository implements FamilyRepositoryInterface
{
    /** @var EntityRepository<Family> */
    private EntityRepository $repository;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private Connection $connection,
    ) {
        $this->repository = $this->entityManager->getRepository(Family::class);
    }

    #[\Override]
    public function save(Family $family): void
    {
        $this->entityManager->persist($family);
    }

    #[\Override]
    public function findById(FamilyId $id): ?Family
    {
        return $this->repository->find($id);
    }

    #[\Override]
    public function findReportingCurrencyForExpenseWrite(FamilyId $id): ?CurrencyCode
    {
        $currency = $this->connection->fetchOne(
            'SELECT reporting_currency FROM families WHERE id = :id FOR SHARE',
            ['id' => $id->toRfc4122()],
        );

        return $currency === false ? null : CurrencyCode::fromString((string) $currency);
    }

    /**
     * @param FamilyId[] $ids
     * @return Family[]
     */
    #[\Override]
    public function findByIds(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        return $this->repository->findBy(['id' => $ids]);
    }
}
