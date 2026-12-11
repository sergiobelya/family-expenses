<?php

namespace App\Family\Application\Query;

use App\Family\Domain\Entity\Family;
use App\Family\Domain\Entity\FamilyMember;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetUserFamilySummariesHandler
{
    public function __construct(
        private FamilyMemberRepositoryInterface $familyMemberRepository,
        private FamilyRepositoryInterface $familyRepository,
    ) {}

    /**
     * @return FamilySummaryView[]
     */
    public function __invoke(GetUserFamilySummariesQuery $query): array
    {
        $memberships = $this->familyMemberRepository->findByUserId($query->userId);
        if ($memberships === []) {
            return [];
        }

        $familyIds = array_map(static fn(FamilyMember $member) => $member->getFamilyId(), $memberships);

        return array_map(
            static fn(Family $family): FamilySummaryView => FamilySummaryView::fromFamily($family),
            $this->familyRepository->findByIds($familyIds),
        );
    }
}
