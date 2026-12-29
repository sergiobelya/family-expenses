<?php

namespace App\Core\Infrastructure\Outbox;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Application\Messenger\CommandFenceContextInterface;
use App\Core\Application\Messenger\CommandFenceValidatorInterface;
use App\Core\Application\Message\AsyncCommandMessageInterface;
use App\Core\Application\Message\AsyncCommandQueueInterface;
use App\Core\Application\Message\InteractiveMessageInterface;
use App\Core\Application\Message\ReportingMessageInterface;
use App\Core\Infrastructure\Persistence\Doctrine\Transaction\DomainEventTransactionCoordinator;
use App\Core\Infrastructure\Persistence\Doctrine\Entity\OutboxMessage;
use App\Core\Infrastructure\Persistence\Doctrine\Repository\OutboxRepository;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Throwable;

final readonly class DoctrineAsyncCommandQueue implements AsyncCommandQueueInterface
{
    public function __construct(
        private Connection $connection,
        private EntityManagerInterface $entityManager,
        private CommandExecutionStoreInterface $executionStore,
        private OutboxRepository $outboxRepository,
        private DomainEventTransactionCoordinator $domainEventTransactionCoordinator,
        private CommandFenceContextInterface $fenceContext,
        private CommandFenceValidatorInterface $fenceValidator,
    ) {}

    #[\Override]
    public function enqueueInteractive(InteractiveMessageInterface $message, string $idempotencyKey): CommandExecution
    {
        return $this->enqueue($message, $idempotencyKey, OutboxTransport::INTERACTIVE);
    }

    #[\Override]
    public function enqueueReporting(ReportingMessageInterface $message, string $idempotencyKey): CommandExecution
    {
        return $this->enqueue($message, $idempotencyKey, OutboxTransport::REPORTING);
    }

    private function enqueue(
        AsyncCommandMessageInterface $message,
        string $idempotencyKey,
        OutboxTransport $transport,
    ): CommandExecution {
        $payload = $message->toPayload();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->domainEventTransactionCoordinator->beginTransaction($this->connection);

        try {
            $fence = $this->fenceContext->currentFence();
            if ($fence !== null) {
                $this->fenceValidator->assertCurrent($fence);
            }

            $start = $this->executionStore->start($idempotencyKey, $message->getCommandType(), $payload, $now);
            if ($start->created) {
                $this->outboxRepository->append(new OutboxMessage(
                    messageType: $message->getCommandType(),
                    payload: $payload,
                    now: $now,
                    kind: OutboxMessageKind::APPLICATION_COMMAND,
                    transport: $transport,
                    idempotencyKey: $idempotencyKey,
                ));
                $dispatchedEventCount = $this->domainEventTransactionCoordinator->getDispatchedEventCount();
                $this->outboxRepository->flush();
                $this->domainEventTransactionCoordinator->flushAfterInTransactionEvents($this->entityManager, $dispatchedEventCount);
            }

            $this->domainEventTransactionCoordinator->commit($this->connection);

            return $start->execution;
        } catch (Throwable $exception) {
            $this->domainEventTransactionCoordinator->rollBack($this->connection);

            throw $exception;
        }
    }
}
