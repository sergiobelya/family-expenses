<?php

namespace App\Family\Application\Query;

use App\Core\Domain\ValueObject\UserId;
use App\Family\Domain\Entity\FamilyMember;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetActiveFamilyMemberUserIdsForNotificationHandler
{
    public function __construct(private FamilyMemberRepositoryInterface $familyMemberRepository) {}

    /**
     * @return list<UserId>
     */
    public function __invoke(GetActiveFamilyMemberUserIdsForNotificationQuery $query): array
    {
        return array_values(array_map(
            static fn(FamilyMember $member) => $member->getUserId(),
            $this->familyMemberRepository->findByFamilyId($query->familyId),
        ));
    }
}
