<?php

namespace App\Family\Infrastructure\Persistence\Doctrine\Repository;

use App\Family\Domain\Entity\Invitation;
use App\Family\Domain\Repository\InvitationRepositoryInterface;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\InvitationId;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;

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
    public function findByTokenHashForUpdate(string $tokenHash): ?Invitation
    {
        $invitation = $this->repository->createQueryBuilder('invitation')
            ->where('invitation.tokenHash = :tokenHash')
            ->setParameter('tokenHash', $tokenHash)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $invitation instanceof Invitation ? $invitation : null;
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
