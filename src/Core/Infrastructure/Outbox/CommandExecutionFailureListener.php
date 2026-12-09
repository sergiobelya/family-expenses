<?php

namespace App\Core\Infrastructure\Outbox;

use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

final readonly class CommandExecutionFailureListener
{
    public function __construct(
        private CommandExecutionStoreInterface $executionStore,
        private CommandExecutionLockInterface $commandExecutionLock,
    ) {}

    #[AsEventListener(event: WorkerMessageFailedEvent::class, priority: 0)]
    public function onMessageFailed(WorkerMessageFailedEvent $event): void
    {
        if ($event->willRetry()) {
            return;
        }

        $message = $event->getEnvelope()->getMessage();
        if (!$message instanceof OutboxEnvelope || !$message->isApplicationCommand() || $message->idempotencyKey === null) {
            return;
        }

        $idempotencyKey = $message->idempotencyKey;
        if (!$this->commandExecutionLock->acquire($idempotencyKey)) {
            return;
        }

        try {
            $execution = $this->executionStore->findByIdempotencyKey($idempotencyKey);
            if ($execution !== null && $execution->status !== CommandExecutionStatus::PENDING) {
                return;
            }

            $this->executionStore->fail($idempotencyKey, ['error' => 'processing_failed']);
        } finally {
            $this->commandExecutionLock->release($idempotencyKey);
        }
    }
}
