<?php

namespace App\Core\Infrastructure\Outbox;

use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Application\Message\AsyncCommandHandlerInterface;
use App\Core\Infrastructure\Persistence\Doctrine\Transaction\DomainEventTransactionCoordinator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Throwable;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class OutboxEnvelopeHandler
{
    /**
     * @param iterable<OutboxEventConsumerInterface> $consumers
     * @param iterable<AsyncCommandHandlerInterface> $commandHandlers
     */
    public function __construct(
        private OutboxInboxStoreInterface $inboxStore,
        private CommandExecutionLockInterface $commandExecutionLock,
        private CommandExecutionStoreInterface $executionStore,
        private EntityManagerInterface $entityManager,
        private DomainEventTransactionCoordinator $domainEventTransactionCoordinator,
        #[AutowireIterator('app.outbox_event_consumer')]
        private iterable $consumers,
        #[AutowireIterator('app.async_command_handler')]
        private iterable $commandHandlers,
    ) {}

    public function __invoke(OutboxEnvelope $envelope): void
    {
        if (!in_array($envelope->version, OutboxEnvelope::SUPPORTED_VERSIONS, true)) {
            throw new UnrecoverableMessageHandlingException('Unsupported outbox envelope version.');
        }
        if (!$envelope->hasValidRouting()) {
            throw new UnrecoverableMessageHandlingException('Outbox envelope has an invalid message kind or destination lane.');
        }

        if ($envelope->isApplicationCommand()) {
            $this->handleApplicationCommand($envelope);

            return;
        }
        if (!$this->inboxStore->claim($envelope)) {
            return;
        }

        $consumers = $this->findConsumers($envelope->messageType);
        if ($consumers === []) {
            throw new UnrecoverableMessageHandlingException('No consumer is registered for this outbox event.');
        }

        foreach ($consumers as $consumer) {
            $consumer->handle($envelope);
        }
    }

    /**
     * @return list<OutboxEventConsumerInterface>
     */
    private function findConsumers(string $messageType): array
    {
        $matchingConsumers = [];

        foreach ($this->consumers as $consumer) {
            if ($consumer->supports($messageType)) {
                $matchingConsumers[] = $consumer;
            }
        }

        return $matchingConsumers;
    }

    private function handleApplicationCommand(OutboxEnvelope $envelope): void
    {
        if ($envelope->idempotencyKey === null) {
            throw new UnrecoverableMessageHandlingException('Async command envelope has no idempotency key.');
        }
        $idempotencyKey = $envelope->idempotencyKey;
        if (!$this->commandExecutionLock->acquire($idempotencyKey)) {
            return;
        }

        try {
            if ($this->inboxStore->isProcessed($envelope)) {
                return;
            }

            $handlers = [];
            foreach ($this->commandHandlers as $handler) {
                if ($handler->supports($envelope->messageType)) {
                    $handlers[] = $handler;
                }
            }

            if (count($handlers) !== 1) {
                throw new UnrecoverableMessageHandlingException('Async command must have exactly one registered handler.');
            }

            $handler = $handlers[0];
            $preparedData = $handler->prepare($envelope->payload, $idempotencyKey);
            $connection = $this->entityManager->getConnection();
            $this->domainEventTransactionCoordinator->beginTransaction($connection);

            try {
                if (!$this->inboxStore->claim($envelope)) {
                    $this->domainEventTransactionCoordinator->commit($connection);

                    return;
                }

                $dispatchedEventCount = $this->domainEventTransactionCoordinator->getDispatchedEventCount();
                $outcome = $handler->commit($preparedData, $idempotencyKey);
                $this->executionStore->succeed($idempotencyKey, $outcome);
                $this->entityManager->flush();
                $this->domainEventTransactionCoordinator->flushAfterInTransactionEvents($this->entityManager, $dispatchedEventCount);
                $this->domainEventTransactionCoordinator->commit($connection);
            } catch (Throwable $exception) {
                $this->domainEventTransactionCoordinator->rollBack($connection);

                throw $exception;
            }
        } finally {
            $this->commandExecutionLock->release($idempotencyKey);
        }
    }
}
