<?php

namespace App\Family\Application\Command;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Domain\ValueObject\InvitationId;
use App\Family\Domain\Exception\FamilyNotFoundException;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use App\Family\Application\Security\InvitationTokenGeneratorInterface;
use App\Family\Application\Security\InvitationTokenHasher;
use App\Family\Domain\Entity\Invitation;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\InvitationRepositoryInterface;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateInvitationHandler
{
    public function __construct(
        private FamilyRepositoryInterface $familyRepository,
        private FamilyMemberRepositoryInterface $familyMemberRepository,
        private InvitationRepositoryInterface $invitationRepository,
        private InvitationTokenGeneratorInterface $tokenGenerator,
        private InvitationTokenHasher $tokenHasher,
        private CommandExecutionStoreInterface $executions,
    ) {}

    public function __invoke(CreateInvitationCommand $command): CreateInvitationResult
    {
        $familyId = $command->familyId;
        $createdByUserId = $command->createdByUserId;
        if (!$this->familyRepository->lockForMembershipMutation($familyId)) {
            throw FamilyNotFoundException::withId((string) $familyId);
        }
        if (!$this->familyMemberRepository->isMember($familyId, $createdByUserId)) {
            throw NotFamilyMemberException::forFamily((string) $command->familyId, (string) $command->createdByUserId);
        }

        $executionStart = $command->idempotencyKey === null
            ? null
            : $this->executions->start(
                $command->idempotencyKey,
                'family.invitation.create',
                [
                    'family_id' => (string) $familyId,
                    'requested_by_user_id' => (string) $createdByUserId,
                    'max_uses' => $command->maxUses,
                    'expires_in_hours' => $command->expiresInHours,
                ],
            );
        if ($executionStart !== null && !$executionStart->created) {
            return $this->resultFromExecution($executionStart->execution, $command->idempotencyKey);
        }

        $rawToken = $command->idempotencyKey === null
            ? $this->tokenGenerator->generateToken()
            : $this->tokenGenerator->generateToken($command->idempotencyKey);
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

        $result = new CreateInvitationResult($invitation->getId(), $rawToken, $invitation->getMaxUses());
        if ($command->idempotencyKey !== null) {
            $this->executions->succeed($command->idempotencyKey, [
                'invitation_id' => (string) $result->invitationId,
                'max_uses' => $result->maxUses,
            ]);
        }

        return $result;
    }

    private function resultFromExecution(CommandExecution $execution, ?string $idempotencyKey): CreateInvitationResult
    {
        $outcome = $execution->outcomePayload;
        $invitationId = $outcome['invitation_id'] ?? null;
        $maxUses = $outcome['max_uses'] ?? null;
        if (
            $execution->status !== CommandExecutionStatus::SUCCEEDED
            || !is_string($invitationId)
            || !(is_int($maxUses) || $maxUses === null)
            || $idempotencyKey === null
        ) {
            throw new LogicException('A completed invitation creation has no successful result.');
        }

        return new CreateInvitationResult(
            InvitationId::fromString($invitationId),
            $this->tokenGenerator->generateToken($idempotencyKey),
            $maxUses,
        );
    }
}
