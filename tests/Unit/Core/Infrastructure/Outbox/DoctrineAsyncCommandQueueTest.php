<?php

namespace App\Tests\Unit\Core\Infrastructure\Outbox;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStartResult;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Application\Message\InteractiveMessageInterface;
use App\Core\Application\Message\ReportingMessageInterface;
use App\Core\Application\Messenger\CommandFence;
use App\Core\Application\Messenger\CommandFenceContextInterface;
use App\Core\Application\Messenger\CommandFenceRejectedException;
use App\Core\Application\Messenger\CommandFenceValidatorInterface;
use App\Core\Domain\ValueObject\CommandExecutionId;
use App\Core\Infrastructure\Outbox\DoctrineAsyncCommandQueue;
use App\Core\Infrastructure\Outbox\OutboxMessageKind;
use App\Core\Infrastructure\Outbox\OutboxTransport;
use App\Core\Infrastructure\Persistence\Doctrine\Entity\OutboxMessage;
use App\Core\Infrastructure\Persistence\Doctrine\Listener\DomainEventsFlushListener;
use App\Core\Infrastructure\Persistence\Doctrine\Repository\OutboxRepository;
use App\Core\Infrastructure\Persistence\Doctrine\Transaction\DomainEventTransactionCoordinator;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

final class DoctrineAsyncCommandQueueTest extends TestCase
{
    public function testRejectsEnqueueWithoutAnActiveCommandTransaction(): void
    {
        $connection = $this->createConnection(false);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Asynchronous commands must be enqueued inside an active transaction.');

        (new DoctrineAsyncCommandQueue(
            $this->createEntityManager($connection),
            $this->createMock(CommandExecutionStoreInterface::class),
            $this->createMock(OutboxRepository::class),
            $this->createTransactionCoordinator(),
            $this->createMock(CommandFenceContextInterface::class),
            $this->createMock(CommandFenceValidatorInterface::class),
        ))->enqueueInteractive(new TestInteractiveMessage(), 'key-1');
    }

    public function testInteractiveCommandAndExecutionAreQueuedAtomically(): void
    {
        $executionStore = $this->createMock(CommandExecutionStoreInterface::class);
        $executionStore->expects(self::once())
            ->method('start')
            ->with('key-1', 'rates.resolve', ['expense_id' => 'expense-1'], self::isInstanceOf(DateTimeImmutable::class))
            ->willReturn(new CommandExecutionStartResult($this->createExecution(), true));

        $outboxRepository = $this->createMock(OutboxRepository::class);
        $outboxRepository->expects(self::once())
            ->method('append')
            ->with(self::callback(static function (OutboxMessage $message): bool {
                return $message->getMessageType() === 'rates.resolve'
                    && $message->getKind() === OutboxMessageKind::APPLICATION_COMMAND
                    && $message->getTransport() === OutboxTransport::INTERACTIVE
                    && $message->getIdempotencyKey() === 'key-1'
                    && $message->getPayload() === ['expense_id' => 'expense-1'];
            }));
        $outboxRepository->expects(self::once())->method('flush');

        $connection = $this->createConnection();

        $result = (new DoctrineAsyncCommandQueue(
            $this->createEntityManager($connection),
            $executionStore,
            $outboxRepository,
            $this->createTransactionCoordinator(),
            $this->createMock(CommandFenceContextInterface::class),
            $this->createMock(CommandFenceValidatorInterface::class),
        ))
            ->enqueueInteractive(new TestInteractiveMessage(), 'key-1');

        self::assertSame(CommandExecutionStatus::PENDING, $result->status);
    }

    public function testReportingCommandUsesReportingLane(): void
    {
        $executionStore = $this->createMock(CommandExecutionStoreInterface::class);
        $executionStore->method('start')->willReturn(new CommandExecutionStartResult($this->createExecution(), true));
        $outboxRepository = $this->createMock(OutboxRepository::class);
        $outboxRepository->expects(self::once())
            ->method('append')
            ->with(self::callback(
                static fn(OutboxMessage $message): bool
                => $message->getTransport() === OutboxTransport::REPORTING,
            ));
        $outboxRepository->expects(self::once())->method('flush');
        $connection = $this->createConnection();

        (new DoctrineAsyncCommandQueue(
            $this->createEntityManager($connection),
            $executionStore,
            $outboxRepository,
            $this->createTransactionCoordinator(),
            $this->createMock(CommandFenceContextInterface::class),
            $this->createMock(CommandFenceValidatorInterface::class),
        ))
            ->enqueueReporting(new TestReportingMessage(), 'key-1');
    }

    public function testIdempotentRequestDoesNotCreateAnotherOutboxMessage(): void
    {
        $executionStore = $this->createMock(CommandExecutionStoreInterface::class);
        $executionStore->method('start')->willReturn(new CommandExecutionStartResult($this->createExecution(), false));
        $outboxRepository = $this->createMock(OutboxRepository::class);
        $outboxRepository->expects(self::never())->method('append');
        $outboxRepository->expects(self::never())->method('flush');
        $connection = $this->createConnection();

        (new DoctrineAsyncCommandQueue(
            $this->createEntityManager($connection),
            $executionStore,
            $outboxRepository,
            $this->createTransactionCoordinator(),
            $this->createMock(CommandFenceContextInterface::class),
            $this->createMock(CommandFenceValidatorInterface::class),
        ))
            ->enqueueInteractive(new TestInteractiveMessage(), 'key-1');
    }

    public function testRollsBackCommandExecutionWhenOutboxPersistenceFails(): void
    {
        $executionStore = $this->createMock(CommandExecutionStoreInterface::class);
        $executionStore->method('start')->willReturn(new CommandExecutionStartResult($this->createExecution(), true));
        $outboxRepository = $this->createMock(OutboxRepository::class);
        $outboxRepository->expects(self::once())->method('append');
        $outboxRepository->expects(self::once())
            ->method('flush')
            ->willThrowException(new RuntimeException('outbox insert failed'));
        $connection = $this->createConnection();

        $this->expectException(RuntimeException::class);
        (new DoctrineAsyncCommandQueue(
            $this->createEntityManager($connection),
            $executionStore,
            $outboxRepository,
            $this->createTransactionCoordinator(),
            $this->createMock(CommandFenceContextInterface::class),
            $this->createMock(CommandFenceValidatorInterface::class),
        ))
            ->enqueueInteractive(new TestInteractiveMessage(), 'key-1');
    }

    public function testCurrentFenceIsValidatedBeforeEnqueue(): void
    {
        $fence = new CommandFence(CommandFence::TELEGRAM_PRIVATE_CHAT, 111, 4, PHP_INT_MAX);
        $context = $this->createMock(CommandFenceContextInterface::class);
        $context->expects(self::once())->method('currentFence')->willReturn($fence);
        $validator = $this->createMock(CommandFenceValidatorInterface::class);
        $validator->expects(self::once())->method('assertCurrent')->with($fence);
        $executionStore = $this->createMock(CommandExecutionStoreInterface::class);
        $executionStore->expects(self::once())
            ->method('start')
            ->willReturn(new CommandExecutionStartResult($this->createExecution(), true));
        $connection = $this->createConnection();

        (new DoctrineAsyncCommandQueue(
            $this->createEntityManager($connection),
            $executionStore,
            $this->createMock(OutboxRepository::class),
            $this->createTransactionCoordinator(),
            $context,
            $validator,
        ))->enqueueInteractive(new TestInteractiveMessage(), 'key-1');
    }

    public function testStaleFenceRollsBackBeforeCreatingExecutionOrOutboxRow(): void
    {
        $fence = new CommandFence(CommandFence::TELEGRAM_PRIVATE_CHAT, 111, 3, PHP_INT_MAX);
        $context = $this->createMock(CommandFenceContextInterface::class);
        $context->method('currentFence')->willReturn($fence);
        $validator = $this->createMock(CommandFenceValidatorInterface::class);
        $validator->expects(self::once())
            ->method('assertCurrent')
            ->with($fence)
            ->willThrowException(CommandFenceRejectedException::stale());
        $executionStore = $this->createMock(CommandExecutionStoreInterface::class);
        $executionStore->expects(self::never())->method('start');
        $outboxRepository = $this->createMock(OutboxRepository::class);
        $outboxRepository->expects(self::never())->method('append');
        $connection = $this->createConnection();

        $this->expectException(CommandFenceRejectedException::class);
        (new DoctrineAsyncCommandQueue(
            $this->createEntityManager($connection),
            $executionStore,
            $outboxRepository,
            $this->createTransactionCoordinator(),
            $context,
            $validator,
        ))->enqueueInteractive(new TestInteractiveMessage(), 'key-1');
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

    private function createConnection(bool $transactionActive = true): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('isTransactionActive')->willReturn($transactionActive);
        $connection->expects(self::never())->method('beginTransaction');
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::never())->method('rollBack');

        return $connection;
    }

    private function createEntityManager(Connection $connection): EntityManagerInterface
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        return $entityManager;
    }

    private function createExecution(): CommandExecution
    {
        return new CommandExecution(
            id: CommandExecutionId::fromString((string) Uuid::v7()),
            idempotencyKey: 'key-1',
            commandType: 'rates.resolve',
            requestPayload: ['expense_id' => 'expense-1'],
            status: CommandExecutionStatus::PENDING,
            outcomePayload: null,
            createdAt: new DateTimeImmutable('2026-12-06T12:00:00+00:00'),
            completedAt: null,
            deliveredAt: null,
        );
    }
}

final readonly class TestInteractiveMessage implements InteractiveMessageInterface
{
    #[\Override]
    public function getCommandType(): string
    {
        return 'rates.resolve';
    }

    #[\Override]
    public function toPayload(): array
    {
        return ['expense_id' => 'expense-1'];
    }
}

final readonly class TestReportingMessage implements ReportingMessageInterface
{
    #[\Override]
    public function getCommandType(): string
    {
        return 'reports.generate';
    }

    #[\Override]
    public function toPayload(): array
    {
        return ['report_id' => 'report-1'];
    }
}
