<?php

namespace App\Family\Application\Query;

use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use App\Family\Domain\Repository\InvitationRepositoryInterface;
use App\Family\Domain\Repository\InvitationUseRepositoryInterface;
use App\Family\Infrastructure\Security\InvitationTokenGenerator;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetJoinInvitationPreviewHandler
{
    public function __construct(
        private InvitationRepositoryInterface $invitationRepository,
        private InvitationUseRepositoryInterface $invitationUseRepository,
        private FamilyRepositoryInterface $familyRepository,
        private FamilyMemberRepositoryInterface $familyMemberRepository,
        private InvitationTokenGenerator $tokenGenerator,
    ) {}

    public function __invoke(GetJoinInvitationPreviewQuery $query): ?JoinInvitationPreview
    {
        $tokenHash = $this->tokenGenerator->hashToken($query->token);
        $invitation = $this->invitationRepository->findByTokenHash($tokenHash);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        if ($invitation === null || !$invitation->isActive($now)) {
            return null;
        }

        if (
            $invitation->getMaxUses() !== null
            && $this->invitationUseRepository->countByInvitationId(
                $invitation->getFamilyId(),
                $invitation->getId(),
            ) >= $invitation->getMaxUses()
        ) {
            return null;
        }

        $family = $this->familyRepository->findById($invitation->getFamilyId());
        if ($family === null) {
            return null;
        }

        return new JoinInvitationPreview(
            familyId: $family->getId(),
            familyName: (string) $family->getName(),
            alreadyMember: $this->familyMemberRepository->isMember($family->getId(), $query->userId),
        );
    }
}
