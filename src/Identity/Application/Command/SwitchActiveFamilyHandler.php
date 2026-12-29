<?php

namespace App\Identity\Application\Command;

use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Domain\Repository\FamilyMembershipInterface;
use App\Identity\Domain\Entity\User;
use App\Identity\Domain\Exception\UserNotFoundException;
use App\Identity\Domain\Repository\UserRepositoryInterface;
use LogicException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
readonly class SwitchActiveFamilyHandler
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private FamilyMembershipInterface $familyMembership,
        private CommandExecutionStoreInterface $executions,
    ) {}

    public function __invoke(SwitchActiveFamilyCommand $command): User
    {
        $user = $this->userRepository->findById($command->userId);
        if ($user === null) {
            throw UserNotFoundException::withId((string) $command->userId);
        }

        if (
            $command->activeFamilyId !== null
            && !$this->familyMembership->isMember($command->activeFamilyId, $command->userId)
        ) {
            throw NotFamilyMemberException::forFamily(
                (string) $command->activeFamilyId,
                (string) $command->userId,
            );
        }

        if ($command->idempotencyKey !== null) {
            $start = $this->executions->start(
                $command->idempotencyKey,
                'identity.active_family.switch',
                [
                    'user_id' => (string) $command->userId,
                    'active_family_id' => $command->activeFamilyId === null ? null : (string) $command->activeFamilyId,
                ],
            );
            if (!$start->created) {
                if ($start->execution->status !== CommandExecutionStatus::SUCCEEDED) {
                    throw new LogicException('A completed active-family switch has no successful result.');
                }

                return $user;
            }
        }

        $user->switchActiveFamily($command->activeFamilyId);
        $this->userRepository->save($user);
        if ($command->idempotencyKey !== null) {
            $this->executions->succeed($command->idempotencyKey, []);
        }

        return $user;
    }
}
