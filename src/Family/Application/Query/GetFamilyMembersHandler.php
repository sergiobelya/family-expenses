<?php

namespace App\Family\Application\Query;

use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Family\Domain\Entity\FamilyMember;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
readonly class GetFamilyMembersHandler
{
    public function __construct(private FamilyMemberRepositoryInterface $familyMemberRepository) {}

    /**
     * @return FamilyMemberView[]
     */
    public function __invoke(GetFamilyMembersQuery $query): array
    {
        $familyId = $query->familyId;
        $userId = $query->requestedByUserId;
        if (!$this->familyMemberRepository->isMember($familyId, $userId)) {
            throw NotFamilyMemberException::forFamily((string) $query->familyId, (string) $query->requestedByUserId);
        }

        return array_map(
            static fn(FamilyMember $member): FamilyMemberView => FamilyMemberView::fromMember($member),
            $this->familyMemberRepository->findByFamilyId($familyId),
        );
    }
}
