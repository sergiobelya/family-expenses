<?php

namespace App\Family\Infrastructure\Persistence\Doctrine\Repository;

use App\Family\Domain\Entity\Family;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Family\Domain\ValueObject\FamilyExpenseWriteSettings;
use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use LogicException;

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
    public function lockForMembershipMutation(FamilyId $id): bool
    {
        return $this->connection->fetchOne(
            'SELECT id FROM families WHERE id = :id FOR NO KEY UPDATE',
            ['id' => $id->toRfc4122()],
        ) !== false;
    }

    #[\Override]
    public function lockForExpenseWrite(FamilyId $id): bool
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('A family expense write lock requires an active transaction.');
        }

        return $this->connection->fetchOne(
            'SELECT id FROM families WHERE id = :id FOR NO KEY UPDATE',
            ['id' => $id->toRfc4122()],
        ) !== false;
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

    #[\Override]
    public function findExpenseWriteSettings(FamilyId $id): ?FamilyExpenseWriteSettings
    {
        $row = $this->connection->fetchAssociative(
            'SELECT reporting_currency, timezone, default_exchange_rate_provider '
            . 'FROM families WHERE id = :id FOR SHARE',
            ['id' => $id->toRfc4122()],
        );
        if ($row === false) {
            return null;
        }

        return new FamilyExpenseWriteSettings(
            CurrencyCode::fromString((string) $row['reporting_currency']),
            Timezone::fromString((string) $row['timezone']),
            $row['default_exchange_rate_provider'] === null
                ? null
                : ExchangeRateProvider::fromString((string) $row['default_exchange_rate_provider']),
        );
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
