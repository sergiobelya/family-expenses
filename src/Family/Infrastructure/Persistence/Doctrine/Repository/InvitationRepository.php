<?php

namespace App\Family\Infrastructure\Persistence\Doctrine\Repository;

use App\Family\Domain\Entity\Invitation;
use App\Family\Domain\Repository\InvitationRepositoryInterface;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\InvitationId;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\DBAL\Types\Types;
use DateTimeImmutable;

final readonly class InvitationRepository implements InvitationRepositoryInterface
{
    /** @var EntityRepository<Invitation> */
    private EntityRepository $repository;

    public function __construct(private EntityManagerInterface $entityManager)
    {
        $this->repository = $this->entityManager->getRepository(Invitation::class);
    }

    #[\Override]
    public function save(Invitation $invitation): void
    {
        $this->entityManager->persist($invitation);
    }

    #[\Override]
    public function findById(FamilyId $familyId, InvitationId $id): ?Invitation
    {
        return $this->repository->findOneBy(['familyId' => $familyId, 'id' => $id]);
    }

    #[\Override]
    public function findByTokenHash(string $tokenHash): ?Invitation
    {
        return $this->repository->findOneBy(['tokenHash' => $tokenHash]);
    }

    #[\Override]
    public function findFamilyIdByTokenHash(string $tokenHash): ?FamilyId
    {
        $familyId = $this->entityManager->getConnection()->fetchOne(
            'SELECT family_id FROM invitations WHERE token_hash = :tokenHash',
            ['tokenHash' => $tokenHash],
        );

        return $familyId === false ? null : FamilyId::fromString((string) $familyId);
    }

    #[\Override]
    public function findByFamilyAndTokenHashForUpdate(FamilyId $familyId, string $tokenHash): ?Invitation
    {
        $invitation = $this->repository->createQueryBuilder('invitation')
            ->where('invitation.familyId = :familyId')
            ->andWhere('invitation.tokenHash = :tokenHash')
            ->setParameter('familyId', $familyId, 'family_id')
            ->setParameter('tokenHash', $tokenHash)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $invitation instanceof Invitation ? $invitation : null;
    }

    /** @return Invitation[] */
    #[\Override]
    public function findActiveByFamilyForUpdate(FamilyId $familyId, DateTimeImmutable $now): array
    {
        $invitations = $this->repository->createQueryBuilder('invitation')
            ->where('invitation.familyId = :familyId')
            ->andWhere('invitation.revokedAt IS NULL')
            ->andWhere('invitation.expiresAt > :now')
            ->setParameter('familyId', $familyId, 'family_id')
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return array_values(array_filter($invitations, static fn(mixed $invitation): bool => $invitation instanceof Invitation));
    }

    /**
     * @return Invitation[]
     */
    #[\Override]
    public function findByFamilyId(FamilyId $familyId): array
    {
        return $this->repository->findBy(['familyId' => $familyId], ['createdAt' => 'DESC']);
    }
}
