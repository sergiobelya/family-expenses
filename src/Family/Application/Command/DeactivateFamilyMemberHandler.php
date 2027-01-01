<?php

namespace App\Family\Application\Command;

use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Family\Domain\Exception\CannotDeactivateLastFamilyMemberException;
use App\Family\Domain\Exception\FamilyMemberNotFoundException;
use App\Family\Domain\Exception\FamilyNotFoundException;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use App\Family\Domain\Repository\InvitationRepositoryInterface;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class DeactivateFamilyMemberHandler
{
    public function __construct(
        private FamilyRepositoryInterface $familyRepository,
        private FamilyMemberRepositoryInterface $familyMemberRepository,
        private InvitationRepositoryInterface $invitationRepository,
    ) {}

    public function __invoke(DeactivateFamilyMemberCommand $command): DeactivateFamilyMemberResult
    {
        $familyId = $command->familyId;
        if (!$this->familyRepository->lockForMembershipMutation($familyId)) {
            throw FamilyNotFoundException::withId((string) $familyId);
        }

        if (!$this->familyMemberRepository->isMember($familyId, $command->deactivatedByUserId)) {
            throw NotFamilyMemberException::forFamily(
                (string) $familyId,
                (string) $command->deactivatedByUserId,
            );
        }

        $member = $this->familyMemberRepository->findActiveByFamilyAndMemberId($familyId, $command->memberId);
        if ($member === null) {
            throw FamilyMemberNotFoundException::create();
        }

        if ($this->familyMemberRepository->countActiveByFamily($familyId) <= 1) {
            throw CannotDeactivateLastFamilyMemberException::create();
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        foreach ($this->invitationRepository->findActiveByFamilyForUpdate($familyId, $now) as $invitation) {
            $invitation->revoke($command->deactivatedByUserId, $now);
            $this->invitationRepository->save($invitation);
        }

        $member->deactivate($command->deactivatedByUserId);
        $this->familyMemberRepository->save($member);

        return new DeactivateFamilyMemberResult($member->getUserId());
    }
}
