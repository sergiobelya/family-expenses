<?php

namespace App\Family\Application\Query;

use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetUserFamilyCountHandler
{
    public function __construct(private FamilyMemberRepositoryInterface $familyMemberRepository) {}

    public function __invoke(GetUserFamilyCountQuery $query): int
    {
        return count($this->familyMemberRepository->findByUserId($query->userId));
    }
}
