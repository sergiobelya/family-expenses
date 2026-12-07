<?php

namespace App\Tests\Unit\Core\Infrastructure\Outbox;

use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Domain\ValueObject\CommandExecutionId;
use App\Core\Infrastructure\Outbox\CommandExecutionFailureListener;
use App\Core\Infrastructure\Outbox\CommandExecutionLockInterface;
use App\Core\Infrastructure\Outbox\OutboxEnvelope;
use App\Core\Infrastructure\Outbox\OutboxMessageKind;
use App\Core\Infrastructure\Outbox\OutboxTransport;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Uid\Uuid;

final class CommandExecutionFailureListenerTest extends TestCase
{
    public function testMarksCommandFailedOnlyAfterRetriesAreExhausted(): void
    {
        $executionStore = $this->createMock(CommandExecutionStoreInterface::class);
        $executionStore->expects(self::once())
            ->method('findByIdempotencyKey')
            ->with('execution-1')
            ->willReturn($this->createExecution(CommandExecutionStatus::PENDING));
        $executionStore->expects(self::once())
            ->method('fail')
            ->with('execution-1', ['error' => 'processing_failed'])
            ->willReturn($this->createExecution());
        $executionLock = $this->createMock(CommandExecutionLockInterface::class);
        $executionLock->expects(self::once())->method('acquire')->with('execution-1')->willReturn(true);
        $executionLock->expects(self::once())->method('release')->with('execution-1');
        $listener = new CommandExecutionFailureListener($executionStore, $executionLock);
        $envelope = new Envelope($this->createCommandEnvelope());

        $retryingEvent = new WorkerMessageFailedEvent($envelope, 'interactive', new RuntimeException());
        $retryingEvent->setForRetry();
        $listener->onMessageFailed($retryingEvent);
        $listener->onMessageFailed(new WorkerMessageFailedEvent($envelope, 'interactive', new RuntimeException()));
    }

    public function testDoesNotFailAnAlreadySucceededCommandAfterDuplicateDeliveryFailure(): void
    {
        $executionStore = $this->createMock(CommandExecutionStoreInterface::class);
        $executionStore->expects(self::once())
            ->method('findByIdempotencyKey')
            ->with('execution-1')
            ->willReturn($this->createExecution(CommandExecutionStatus::SUCCEEDED));
        $executionStore->expects(self::never())->method('fail');
        $executionLock = $this->createMock(CommandExecutionLockInterface::class);
        $executionLock->expects(self::once())->method('acquire')->with('execution-1')->willReturn(true);
        $executionLock->expects(self::once())->method('release')->with('execution-1');

        $listener = new CommandExecutionFailureListener($executionStore, $executionLock);
        $listener->onMessageFailed(new WorkerMessageFailedEvent(
            new Envelope($this->createCommandEnvelope()),
            'reporting',
            new RuntimeException(),
        ));
    }

    public function testDoesNotFailExecutionWhileAnotherWorkerHoldsItsLock(): void
    {
        $executionStore = $this->createMock(CommandExecutionStoreInterface::class);
        $executionStore->expects(self::never())->method('findByIdempotencyKey');
        $executionStore->expects(self::never())->method('fail');
        $executionLock = $this->createMock(CommandExecutionLockInterface::class);
        $executionLock->expects(self::once())->method('acquire')->with('execution-1')->willReturn(false);
        $executionLock->expects(self::never())->method('release');

        $listener = new CommandExecutionFailureListener($executionStore, $executionLock);
        $listener->onMessageFailed(new WorkerMessageFailedEvent(
            new Envelope($this->createCommandEnvelope()),
            'reporting',
            new RuntimeException(),
        ));
    }

    public function testDoesNotChangeExecutionForDomainEvents(): void
    {
        $executionStore = $this->createMock(CommandExecutionStoreInterface::class);
        $executionStore->expects(self::never())->method('fail');
        $executionLock = $this->createMock(CommandExecutionLockInterface::class);
        $executionLock->expects(self::never())->method('acquire');
        $listener = new CommandExecutionFailureListener($executionStore, $executionLock);
        $event = new WorkerMessageFailedEvent(
            new Envelope(new OutboxEnvelope(
                messageId: 'message-1',
                messageType: 'family.created',
                payload: [],
                occurredAt: new DateTimeImmutable(),
            )),
            'domain-events',
            new RuntimeException(),
        );

        $listener->onMessageFailed($event);
    }

    private function createCommandEnvelope(): OutboxEnvelope
    {
        return new OutboxEnvelope(
            messageId: 'message-1',
            messageType: 'reports.generate',
            payload: [],
            occurredAt: new DateTimeImmutable(),
            kind: OutboxMessageKind::APPLICATION_COMMAND,
            transport: OutboxTransport::REPORTING,
            idempotencyKey: 'execution-1',
        );
    }

    private function createExecution(
        CommandExecutionStatus $status = CommandExecutionStatus::FAILED,
    ): CommandExecution {
        return new CommandExecution(
            id: CommandExecutionId::fromString((string) Uuid::v7()),
            idempotencyKey: 'execution-1',
            commandType: 'reports.generate',
            requestPayload: [],
            status: $status,
            outcomePayload: match ($status) {
                CommandExecutionStatus::PENDING => null,
                CommandExecutionStatus::FAILED => ['error' => 'processing_failed'],
                CommandExecutionStatus::SUCCEEDED => ['done' => true],
            },
            createdAt: new DateTimeImmutable(),
            completedAt: $status === CommandExecutionStatus::PENDING ? null : new DateTimeImmutable(),
            deliveredAt: null,
        );
    }
}
