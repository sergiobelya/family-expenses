<?php

namespace App\Core\Infrastructure\Outbox;

use App\Core\Application\CommandExecution\CommandExecutionOutcomeAvailable;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class CommandExecutionOutcomeEventDispatcher
{
    public function __construct(private EventDispatcherInterface $events) {}

    #[AsEventListener(event: WorkerMessageHandledEvent::class)]
    public function onMessageHandled(WorkerMessageHandledEvent $event): void
    {
        $this->dispatchAvailable($event->getEnvelope()->getMessage());
    }

    #[AsEventListener(event: WorkerMessageFailedEvent::class, priority: -100)]
    public function onMessageFailed(WorkerMessageFailedEvent $event): void
    {
        if ($event->willRetry()) {
            return;
        }

        $this->dispatchAvailable($event->getEnvelope()->getMessage());
    }

    private function dispatchAvailable(object $message): void
    {
        if (
            !$message instanceof OutboxEnvelope
            || !$message->isApplicationCommand()
            || $message->idempotencyKey === null
        ) {
            return;
        }

        $this->events->dispatch(new CommandExecutionOutcomeAvailable(
            $message->messageType,
            $message->idempotencyKey,
        ));
    }
}
