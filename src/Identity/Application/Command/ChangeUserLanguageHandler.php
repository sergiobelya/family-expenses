<?php

namespace App\Identity\Application\Command;

use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Identity\Domain\Entity\User;
use App\Identity\Domain\Exception\UserNotFoundException;
use App\Identity\Domain\Repository\UserRepositoryInterface;
use LogicException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
readonly class ChangeUserLanguageHandler
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private CommandExecutionStoreInterface $executions,
    ) {}

    public function __invoke(ChangeUserLanguageCommand $command): User
    {
        $user = $this->userRepository->findById($command->userId);
        if ($user === null) {
            throw UserNotFoundException::withId((string) $command->userId);
        }

        if ($command->idempotencyKey !== null) {
            $start = $this->executions->start(
                $command->idempotencyKey,
                'identity.language.change',
                ['user_id' => (string) $command->userId, 'language' => $command->language],
            );
            if (!$start->created) {
                if ($start->execution->status !== CommandExecutionStatus::SUCCEEDED) {
                    throw new LogicException('A completed language change has no successful result.');
                }

                return $user;
            }
        }

        $user->setLanguage($command->language);
        $this->userRepository->save($user);
        if ($command->idempotencyKey !== null) {
            $this->executions->succeed($command->idempotencyKey, []);
        }

        return $user;
    }
}
