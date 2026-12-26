<?php

namespace App\Family\Application\Command;

use App\Family\Domain\Entity\FamilyMember;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Entity\InvitationUse;
use App\Family\Domain\Entity\Invitation;
use App\Family\Domain\Enum\FamilyMemberStatus;
use App\Family\Domain\Exception\FamilyNotFoundException;
use App\Family\Domain\Exception\InvitationExpiredException;
use App\Family\Domain\Exception\InvitationLimitExceededException;
use App\Family\Domain\Exception\InvitationNotFoundException;
use App\Family\Domain\Exception\InvitationRevokedException;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use App\Family\Domain\Repository\InvitationRepositoryInterface;
use App\Family\Domain\Repository\InvitationUseRepositoryInterface;
use App\Family\Application\Security\InvitationTokenHasher;
use App\Core\Domain\ValueObject\UserId;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
readonly class JoinFamilyByInvitationHandler
{
    public function __construct(
        private FamilyRepositoryInterface $familyRepository,
        private FamilyMemberRepositoryInterface $familyMemberRepository,
        private InvitationRepositoryInterface $invitationRepository,
        private InvitationUseRepositoryInterface $invitationUseRepository,
        private InvitationTokenHasher $tokenHasher,
    ) {}

    public function __invoke(JoinFamilyByInvitationCommand $command): JoinFamilyByInvitationResult
    {
        $tokenHash = $this->tokenHasher->hash($command->token);
        $invitation = $this->invitationRepository->findByTokenHashForUpdate($tokenHash);
        if ($invitation === null) {
            throw InvitationNotFoundException::create();
        }

        $family = $this->getFamilyWithMembershipLock($invitation);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $existingMembership = $this->familyMemberRepository->findByFamilyAndUserIncludingInactive(
            $family->getId(),
            $command->userId,
        );
        if ($existingMembership?->isActive()) {
            return new JoinFamilyByInvitationResult($family->getId(), (string) $family->getName(), true);
        }

        $this->assertInvitationUsable($invitation, $now);
        $this->consumeInvitationUse($invitation, $command->userId, $now);
        $this->saveMembership($family, $invitation, $command->userId, $existingMembership, $now);

        return new JoinFamilyByInvitationResult($family->getId(), (string) $family->getName(), false);
    }

    private function getFamilyWithMembershipLock(Invitation $invitation): Family
    {
        $family = $this->familyRepository->findById($invitation->getFamilyId());
        if ($family === null || !$this->familyRepository->lockForMembershipMutation($invitation->getFamilyId())) {
            throw FamilyNotFoundException::withId((string) $invitation->getFamilyId());
        }

        return $family;
    }

    private function assertInvitationUsable(Invitation $invitation, DateTimeImmutable $now): void
    {
        if ($invitation->isRevoked()) {
            throw InvitationRevokedException::create();
        }
        if ($invitation->isExpired($now)) {
            throw InvitationExpiredException::create();
        }
    }

    private function consumeInvitationUse(Invitation $invitation, UserId $userId, DateTimeImmutable $now): void
    {
        $invitationUse = new InvitationUse(
            invitationId: $invitation->getId(),
            joinedUserId: $userId,
            now: $now,
        );
        if ($this->invitationUseRepository->insertIfUnderLimit($invitation->getFamilyId(), $invitationUse)) {
            return;
        }

        $currentUses = $this->invitationUseRepository->countByInvitationId(
            $invitation->getFamilyId(),
            $invitation->getId(),
        );
        if (!$invitation->canBeUsed($currentUses, $now)) {
            throw InvitationLimitExceededException::create();
        }
        throw InvitationExpiredException::create();
    }

    private function saveMembership(
        Family $family,
        Invitation $invitation,
        UserId $userId,
        ?FamilyMember $existingMembership,
        DateTimeImmutable $now,
    ): void {
        try {
            if ($existingMembership === null) {
                $member = FamilyMember::join(
                    familyId: $family->getId(),
                    userId: $userId,
                    invitationId: $invitation->getId(),
                    status: FamilyMemberStatus::ACTIVE,
                    now: $now,
                );
            } else {
                $member = $existingMembership;
                $member->reactivate($invitation->getId(), $now);
            }
            $this->familyMemberRepository->save($member);
        } catch (UniqueConstraintViolationException $exception) {
            throw InvitationExpiredException::create(previous: $exception);
        }
    }
}
