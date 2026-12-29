<?php

namespace App\Family\Application\Command;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\Message\AsyncCommandQueueInterface;
use App\Family\Application\Message\NotifyFamilyMemberJoinedMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class QueueFamilyMemberJoinedNotificationHandler
{
    public function __construct(private AsyncCommandQueueInterface $commandQueue) {}

    public function __invoke(QueueFamilyMemberJoinedNotificationCommand $command): CommandExecution
    {
        $message = new NotifyFamilyMemberJoinedMessage(
            $command->familyId,
            $command->joinedUserId,
            $command->recipientUserId,
            $command->eventId,
        );

        return $this->commandQueue->enqueueInteractive($message, $message->idempotencyKey());
    }
}
