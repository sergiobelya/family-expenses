<?php

namespace App\Tests\Unit\Core\Infrastructure\Outbox;

use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\Message\AsyncCommandHandlerInterface;
use App\Core\Domain\ValueObject\CommandExecutionId;
use App\Core\Infrastructure\Outbox\CommandExecutionLockInterface;
use App\Core\Infrastructure\Outbox\OutboxEnvelope;
use App\Core\Infrastructure\Outbox\OutboxEnvelopeHandler;
use App\Core\Infrastructure\Outbox\OutboxEventConsumerInterface;
use App\Core\Infrastructure\Outbox\OutboxInboxStoreInterface;
use App\Core\Infrastructure\Outbox\OutboxMessageKind;
use App\Core\Infrastructure\Outbox\OutboxTransport;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use App\Core\Infrastructure\Persistence\Doctrine\Listener\DomainEventsFlushListener;
use App\Core\Infrastructure\Persistence\Doctrine\Transaction\DomainEventTransactionCoordinator;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

final class OutboxEnvelopeHandlerTest extends TestCase
{
    public function testDispatchesEnvelopeToMatchingConsumerOnce(): void
    {
        $envelope = $this->createEnvelope();
        $inboxStore = $this->createMock(OutboxInboxStoreInterface::class);
        $inboxStore->expects(self::once())->method('claim')->with($envelope)->willReturn(true);

        $consumer = $this->createMock(OutboxEventConsumerInterface::class);
        $consumer->expects(self::once())->method('supports')->with('family.created')->willReturn(true);
        $consumer->expects(self::once())->method('handle')->with($envelope);

        $this->createHandler($inboxStore, [$consumer])($envelope);
    }

    public function testSkipsDuplicateEnvelope(): void
    {
        $envelope = $this->createEnvelope();
        $inboxStore = $this->createMock(OutboxInboxStoreInterface::class);
        $inboxStore->expects(self::once())->method('claim')->with($envelope)->willReturn(false);

        $consumer = $this->createMock(OutboxEventConsumerInterface::class);
        $consumer->expects(self::never())->method('handle');

        $this->createHandler($inboxStore, [$consumer])($envelope);
    }

    public function testRejectsUnsupportedEnvelopeVersion(): void
    {
        $envelope = new OutboxEnvelope(
            messageId: 'message-123',
            messageType: 'family.created',
            payload: [],
            occurredAt: new DateTimeImmutable(),
            version: '3.0',
        );
        $inboxStore = $this->createMock(OutboxInboxStoreInterface::class);
        $inboxStore->expects(self::never())->method('claim');

        $this->expectException(UnrecoverableMessageHandlingException::class);
        $this->createHandler($inboxStore)($envelope);
    }

    public function testRejectsEnvelopeWithoutRegisteredConsumer(): void
    {
        $envelope = $this->createEnvelope();
        $inboxStore = $this->createMock(OutboxInboxStoreInterface::class);
        $inboxStore->expects(self::once())->method('claim')->with($envelope)->willReturn(true);

        $consumer = $this->createMock(OutboxEventConsumerInterface::class);
        $consumer->expects(self::once())->method('supports')->with('family.created')->willReturn(false);

        $this->expectException(UnrecoverableMessageHandlingException::class);
        $this->createHandler($inboxStore, [$consumer])($envelope);
    }

    public function testPropagatesConsumerFailureForMessengerRetry(): void
    {
        $envelope = $this->createEnvelope();
        $inboxStore = $this->createMock(OutboxInboxStoreInterface::class);
        $inboxStore->method('claim')->willReturn(true);

        $consumer = $this->createMock(OutboxEventConsumerInterface::class);
        $consumer->method('supports')->willReturn(true);
        $consumer->expects(self::once())
            ->method('handle')
            ->with($envelope)
            ->willThrowException(new RuntimeException('Consumer failed.'));

        $this->expectException(RuntimeException::class);
        $this->createHandler($inboxStore, [$consumer])($envelope);
    }

    private function createEnvelope(): OutboxEnvelope
    {
        return new OutboxEnvelope(
            messageId: 'message-123',
            messageType: 'family.created',
            payload: ['family_id' => 'family-123'],
            occurredAt: new DateTimeImmutable('2026-12-06T12:00:00+00:00'),
        );
    }

    public function testRunsAsyncCommandAndPersistsItsOutcome(): void
    {
        $envelope = new OutboxEnvelope(
            messageId: 'message-456',
            messageType: 'reports.generate',
            payload: ['family_id' => 'family-123'],
            occurredAt: new DateTimeImmutable('2026-12-06T12:00:00+00:00'),
            kind: OutboxMessageKind::APPLICATION_COMMAND,
            transport: OutboxTransport::REPORTING,
            idempotencyKey: 'execution-123',
        );
        $inboxStore = $this->createMock(OutboxInboxStoreInterface::class);
        $inboxStore->expects(self::once())->method('claim')->with($envelope)->willReturn(true);
        $commandHandler = $this->createMock(AsyncCommandHandlerInterface::class);
        $commandHandler->expects(self::once())->method('supports')->with('reports.generate')->willReturn(true);
        $commandHandler->expects(self::once())
            ->method('prepare')
            ->with(['family_id' => 'family-123'], 'execution-123')
            ->willReturn(['resolved_rates' => []]);
        $commandHandler->expects(self::once())
            ->method('commit')
            ->with(['resolved_rates' => []], 'execution-123')
            ->willReturn(['report_id' => 'report-1']);
        $executionStore = $this->createMock(CommandExecutionStoreInterface::class);
        $executionStore->expects(self::once())
            ->method('succeed')
            ->with('execution-123', ['report_id' => 'report-1'])
            ->willReturn($this->createExecution());
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->expects(self::once())->method('flush');

        $this->createHandler(
            $inboxStore,
            commandHandlers: [$commandHandler],
            executionStore: $executionStore,
            entityManager: $entityManager,
        )($envelope);
    }

    public function testSkipsAlreadyProcessedAsyncCommandBeforePreparingIt(): void
    {
        $envelope = $this->createCommandEnvelope();
        $inboxStore = $this->createMock(OutboxInboxStoreInterface::class);
        $inboxStore->expects(self::once())->method('isProcessed')->with($envelope)->willReturn(true);
        $inboxStore->expects(self::never())->method('claim');

        $commandHandler = $this->createMock(AsyncCommandHandlerInterface::class);
        $commandHandler->method('supports')->willReturn(true);
        $commandHandler->expects(self::never())->method('prepare');
        $commandHandler->expects(self::never())->method('commit');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('getConnection');

        $this->createHandler(
            $inboxStore,
            commandHandlers: [$commandHandler],
            entityManager: $entityManager,
        )($envelope);
    }

    public function testDoesNotPrepareAnAsyncCommandAgainWhileTheFirstDeliveryIsPreparing(): void
    {
        $envelope = $this->createCommandEnvelope();
        $inboxStore = $this->createMock(OutboxInboxStoreInterface::class);
        $inboxStore->expects(self::once())
            ->method('isProcessed')
            ->with($envelope)
            ->willReturn(false);
        $inboxStore->expects(self::once())
            ->method('claim')
            ->with($envelope)
            ->willReturn(true);

        $executionLock = $this->createMock(CommandExecutionLockInterface::class);
        $executionLock->expects(self::exactly(2))
            ->method('acquire')
            ->with('execution-123')
            ->willReturnOnConsecutiveCalls(true, false);
        $executionLock->expects(self::once())->method('release')->with('execution-123');

        $invoker = new class {
            public ?OutboxEnvelopeHandler $handler = null;

            public function invoke(OutboxEnvelope $envelope): void
            {
                if ($this->handler === null) {
                    throw new RuntimeException('Handler was not initialized.');
                }

                ($this->handler)($envelope);
            }
        };
        $prepareCalls = 0;
        $commandHandler = $this->createMock(AsyncCommandHandlerInterface::class);
        $commandHandler->method('supports')->willReturn(true);
        $commandHandler->expects(self::once())->method('prepare')->willReturnCallback(
            function () use ($invoker, &$prepareCalls, $envelope): array {
                ++$prepareCalls;
                if ($prepareCalls === 1) {
                    $invoker->invoke($envelope);
                }

                return ['prepared' => true];
            },
        );
        $commandHandler->expects(self::once())->method('commit')->willReturn(['done' => true]);

        $executionStore = $this->createMock(CommandExecutionStoreInterface::class);
        $executionStore->expects(self::once())
            ->method('succeed')
            ->willReturn($this->createExecution());

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->expects(self::once())->method('flush');

        $invoker->handler = $this->createHandler(
            $inboxStore,
            commandHandlers: [$commandHandler],
            executionStore: $executionStore,
            entityManager: $entityManager,
            executionLock: $executionLock,
        );
        $invoker->invoke($envelope);

        self::assertSame(1, $prepareCalls);
    }

    public function testReleasesExecutionLockWhenPreparationFails(): void
    {
        $inboxStore = $this->createMock(OutboxInboxStoreInterface::class);
        $inboxStore->method('isProcessed')->willReturn(false);
        $commandHandler = $this->createMock(AsyncCommandHandlerInterface::class);
        $commandHandler->method('supports')->willReturn(true);
        $commandHandler->expects(self::once())
            ->method('prepare')
            ->willThrowException(new RuntimeException('Preparation failed.'));
        $executionLock = $this->createMock(CommandExecutionLockInterface::class);
        $executionLock->expects(self::once())->method('acquire')->with('execution-123')->willReturn(true);
        $executionLock->expects(self::once())->method('release')->with('execution-123');

        $this->expectException(RuntimeException::class);
        $this->createHandler(
            $inboxStore,
            commandHandlers: [$commandHandler],
            executionLock: $executionLock,
        )($this->createCommandEnvelope());
    }

    public function testPreparesAsyncCommandBeforeOpeningTheFinalizationTransaction(): void
    {
        $events = [];
        $envelope = $this->createCommandEnvelope();
        $inboxStore = $this->createMock(OutboxInboxStoreInterface::class);
        $inboxStore->expects(self::once())->method('claim')->willReturnCallback(static function () use (&$events): bool {
            $events[] = 'claim';

            return true;
        });
        $commandHandler = $this->createMock(AsyncCommandHandlerInterface::class);
        $commandHandler->method('supports')->willReturn(true);
        $commandHandler->expects(self::once())->method('prepare')->willReturnCallback(
            static function () use (&$events): array {
                $events[] = 'prepare';

                return ['prepared' => true];
            },
        );
        $commandHandler->expects(self::once())->method('commit')->willReturnCallback(
            static function () use (&$events): array {
                $events[] = 'commit_handler';

                return ['done' => true];
            },
        );
        $executionStore = $this->createMock(CommandExecutionStoreInterface::class);
        $executionStore->expects(self::once())->method('succeed')->willReturnCallback(
            static function () use (&$events): CommandExecution {
                $events[] = 'outcome';

                return new CommandExecution(
                    id: CommandExecutionId::fromString((string) Uuid::v7()),
                    idempotencyKey: 'execution-123',
                    commandType: 'reports.generate',
                    requestPayload: [],
                    status: CommandExecutionStatus::SUCCEEDED,
                    outcomePayload: ['done' => true],
                    createdAt: new DateTimeImmutable(),
                    completedAt: new DateTimeImmutable(),
                    deliveredAt: null,
                );
            },
        );
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('beginTransaction')->willReturnCallback(
            static function () use (&$events): void {
                $events[] = 'begin';
            },
        );
        $connection->expects(self::once())->method('commit')->willReturnCallback(
            static function () use (&$events): void {
                $events[] = 'commit';
            },
        );
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->expects(self::once())->method('flush')->willReturnCallback(
            static function () use (&$events): void {
                $events[] = 'flush';
            },
        );

        $this->createHandler(
            $inboxStore,
            commandHandlers: [$commandHandler],
            executionStore: $executionStore,
            entityManager: $entityManager,
        )($envelope);

        self::assertSame(['prepare', 'begin', 'claim', 'commit_handler', 'outcome', 'flush', 'commit'], $events);
    }

    public function testRejectsApplicationCommandWithoutIdempotencyKey(): void
    {
        $envelope = new OutboxEnvelope(
            messageId: 'message-456',
            messageType: 'reports.generate',
            payload: [],
            occurredAt: new DateTimeImmutable(),
            kind: OutboxMessageKind::APPLICATION_COMMAND,
            transport: OutboxTransport::REPORTING,
        );
        $inboxStore = $this->createMock(OutboxInboxStoreInterface::class);
        $inboxStore->expects(self::never())->method('claim');

        $this->expectException(UnrecoverableMessageHandlingException::class);
        $this->createHandler($inboxStore)($envelope);
    }

    /**
     * @param iterable<OutboxEventConsumerInterface> $consumers
     * @param iterable<AsyncCommandHandlerInterface> $commandHandlers
     */
    private function createHandler(
        OutboxInboxStoreInterface $inboxStore,
        iterable $consumers = [],
        iterable $commandHandlers = [],
        ?CommandExecutionStoreInterface $executionStore = null,
        ?EntityManagerInterface $entityManager = null,
        ?CommandExecutionLockInterface $executionLock = null,
    ): OutboxEnvelopeHandler {
        if ($executionLock === null) {
            $executionLock = $this->createMock(CommandExecutionLockInterface::class);
            $executionLock->method('acquire')->willReturn(true);
        }

        return new OutboxEnvelopeHandler(
            $inboxStore,
            $executionLock,
            $executionStore ?? $this->createMock(CommandExecutionStoreInterface::class),
            $entityManager ?? $this->createMock(EntityManagerInterface::class),
            $this->createTransactionCoordinator(),
            $consumers,
            $commandHandlers,
        );
    }

    private function createTransactionCoordinator(): DomainEventTransactionCoordinator
    {
        return new DomainEventTransactionCoordinator(
            new DomainEventsFlushListener(
                $this->createMock(MessageBusInterface::class),
                $this->createMock(MessageBusInterface::class),
                new NullLogger(),
            ),
            10,
        );
    }

    private function createCommandEnvelope(): OutboxEnvelope
    {
        return new OutboxEnvelope(
            messageId: 'message-456',
            messageType: 'reports.generate',
            payload: ['family_id' => 'family-123'],
            occurredAt: new DateTimeImmutable('2026-12-06T12:00:00+00:00'),
            kind: OutboxMessageKind::APPLICATION_COMMAND,
            transport: OutboxTransport::REPORTING,
            idempotencyKey: 'execution-123',
        );
    }

    private function createExecution(): CommandExecution
    {
        return new CommandExecution(
            id: CommandExecutionId::fromString((string) Uuid::v7()),
            idempotencyKey: 'execution-123',
            commandType: 'reports.generate',
            requestPayload: ['family_id' => 'family-123'],
            status: CommandExecutionStatus::SUCCEEDED,
            outcomePayload: ['report_id' => 'report-1'],
            createdAt: new DateTimeImmutable(),
            completedAt: new DateTimeImmutable(),
            deliveredAt: null,
        );
    }
}
