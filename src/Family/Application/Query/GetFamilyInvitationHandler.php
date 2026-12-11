<?php

namespace App\Family\Application\Query;

use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\InvitationRepositoryInterface;
use App\Family\Domain\Repository\InvitationUseRepositoryInterface;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetFamilyInvitationHandler
{
    public function __construct(
        private FamilyMemberRepositoryInterface $familyMemberRepository,
        private InvitationRepositoryInterface $invitationRepository,
        private InvitationUseRepositoryInterface $invitationUseRepository,
    ) {}

    public function __invoke(GetFamilyInvitationQuery $query): ?FamilyInvitationView
    {
        if (!$this->familyMemberRepository->isMember($query->familyId, $query->requestedByUserId)) {
            throw NotFamilyMemberException::forFamily((string) $query->familyId, (string) $query->requestedByUserId);
        }

        $invitation = $this->invitationRepository->findById($query->familyId, $query->invitationId);
        if ($invitation === null) {
            return null;
        }

        $usesCount = $this->invitationUseRepository->countByInvitationId($query->familyId, $query->invitationId);

        return FamilyInvitationView::fromInvitation(
            $invitation,
            $usesCount,
            new DateTimeImmutable('now', new DateTimeZone('UTC')),
        );
    }
}
