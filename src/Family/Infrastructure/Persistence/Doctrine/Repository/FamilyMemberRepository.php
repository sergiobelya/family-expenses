<?php

namespace App\Family\Infrastructure\Persistence\Doctrine\Repository;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\FamilyMemberId;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Domain\Entity\FamilyMember;
use App\Family\Domain\Enum\FamilyMemberStatus;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;

final readonly class FamilyMemberRepository implements FamilyMemberRepositoryInterface
{
    /** @var EntityRepository<FamilyMember> */
    private EntityRepository $repository;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private Connection $connection,
    ) {
        $this->repository = $this->entityManager->getRepository(FamilyMember::class);
    }

    #[\Override]
    public function save(FamilyMember $member): void
    {
        $this->entityManager->persist($member);
    }

    #[\Override]
    public function isMember(FamilyId $familyId, UserId $userId): bool
    {
        return $this->findByFamilyAndUser($familyId, $userId) !== null;
    }

    #[\Override]
    public function findByFamilyAndUser(FamilyId $familyId, UserId $userId): ?FamilyMember
    {
        return $this->repository->findOneBy([
            'familyId' => $familyId,
            'userId' => $userId,
            'status' => FamilyMemberStatus::ACTIVE,
        ]);
    }

    #[\Override]
    public function findByFamilyAndUserIncludingInactive(FamilyId $familyId, UserId $userId): ?FamilyMember
    {
        $member = $this->repository->findOneBy([
            'familyId' => $familyId,
            'userId' => $userId,
        ]);

        if ($member !== null) {
            $this->entityManager->refresh($member);
        }

        return $member;
    }

    #[\Override]
    public function findActiveByFamilyAndMemberId(FamilyId $familyId, FamilyMemberId $memberId): ?FamilyMember
    {
        return $this->repository->findOneBy([
            'familyId' => $familyId,
            'id' => $memberId,
            'status' => FamilyMemberStatus::ACTIVE,
        ]);
    }

    #[\Override]
    public function countActiveByFamily(FamilyId $familyId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM family_members WHERE family_id = :familyId AND status = :status',
            [
                'familyId' => $familyId->toRfc4122(),
                'status' => FamilyMemberStatus::ACTIVE->value,
            ],
        );
    }

    /**
     * @return FamilyMember[]
     */
    #[\Override]
    public function findByFamilyId(FamilyId $familyId): array
    {
        return $this->repository->findBy(['familyId' => $familyId, 'status' => FamilyMemberStatus::ACTIVE]);
    }

    /**
     * @return FamilyMember[]
     */
    #[\Override]
    public function findByUserId(UserId $userId): array
    {
        return $this->repository->findBy(['userId' => $userId, 'status' => FamilyMemberStatus::ACTIVE]);
    }
}
