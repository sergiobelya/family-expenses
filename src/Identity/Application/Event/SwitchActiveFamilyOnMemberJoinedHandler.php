<?php

namespace App\Identity\Application\Event;

use App\Family\Domain\Event\MemberJoined;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Identity\Application\Command\SwitchActiveFamilyCommand;
use App\Identity\Domain\Repository\UserRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'event.bus')]
final readonly class SwitchActiveFamilyOnMemberJoinedHandler
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private MessageBusDispatcherInterface $messageBusDispatcher,
    ) {}

    public function __invoke(MemberJoined $event): void
    {
        if ($this->userRepository->findById($event->userId) === null) {
            return;
        }

        $this->messageBusDispatcher->dispatchCommand(
            new SwitchActiveFamilyCommand($event->userId, $event->familyId),
        );
    }
}
