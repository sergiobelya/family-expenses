<?php

namespace App\Family\Application\Command;

use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Family\Application\Security\InvitationTokenGeneratorInterface;
use App\Family\Application\Security\InvitationTokenHasher;
use App\Family\Domain\Entity\Invitation;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\InvitationRepositoryInterface;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
readonly class CreateInvitationHandler
{
    public function __construct(
        private FamilyMemberRepositoryInterface $familyMemberRepository,
        private InvitationRepositoryInterface $invitationRepository,
        private InvitationTokenGeneratorInterface $tokenGenerator,
        private InvitationTokenHasher $tokenHasher,
    ) {}

    public function __invoke(CreateInvitationCommand $command): CreateInvitationResult
    {
        $familyId = $command->familyId;
        $createdByUserId = $command->createdByUserId;
        if (!$this->familyMemberRepository->isMember($familyId, $createdByUserId)) {
            throw NotFamilyMemberException::forFamily((string) $command->familyId, (string) $command->createdByUserId);
        }

        $rawToken = $this->tokenGenerator->generateToken();
        $tokenHash = $this->tokenHasher->hash($rawToken);

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $hours = $command->expiresInHours ?? Invitation::DEFAULT_EXPIRATION_HOURS;
        $expiresAt = $now->modify(sprintf('+%d hours', $hours));

        $invitation = Invitation::create(
            familyId: $familyId,
            createdByUserId: $createdByUserId,
            tokenHash: $tokenHash,
            expiresAt: $expiresAt,
            maxUses: $command->maxUses,
            now: $now,
        );

        $this->invitationRepository->save($invitation);

        return new CreateInvitationResult($invitation->getId(), $rawToken, $invitation->getMaxUses());
    }
}
