<?php

namespace App\Tests\Unit\Core\Infrastructure\Outbox;

use App\Core\Infrastructure\Outbox\OutboxEnvelope;
use App\Core\Infrastructure\Outbox\OutboxMessageKind;
use App\Core\Infrastructure\Outbox\OutboxTransport;
use App\Core\Infrastructure\Outbox\SelectiveDoctrineTransactionMiddleware;
use App\Core\Infrastructure\Persistence\Doctrine\Listener\DomainEventsFlushListener;
use App\Core\Infrastructure\Persistence\Doctrine\Transaction\DomainEventTransactionCoordinator;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\MessageBusInterface;

final class SelectiveDoctrineTransactionMiddlewareTest extends TestCase
{
    public function testSkipsOuterTransactionForApplicationCommandEnvelopes(): void
    {
        $envelope = new Envelope(new OutboxEnvelope(
            messageId: 'message-1',
            messageType: 'reports.generate',
            payload: [],
            occurredAt: new DateTimeImmutable(),
            kind: OutboxMessageKind::APPLICATION_COMMAND,
            transport: OutboxTransport::REPORTING,
            idempotencyKey: 'execution-1',
        ));
        $managerRegistry = $this->createMock(ManagerRegistry::class);
        $managerRegistry->expects(self::never())->method('getManager');
        $this->dispatch($envelope, $managerRegistry);
    }

    public function testKeepsTransactionForDomainEventEnvelopes(): void
    {
        $envelope = new Envelope(new OutboxEnvelope(
            messageId: 'message-1',
            messageType: 'family.created',
            payload: [],
            occurredAt: new DateTimeImmutable(),
        ));
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->expects(self::once())->method('flush');
        $managerRegistry = $this->createMock(ManagerRegistry::class);
        $managerRegistry->expects(self::once())->method('getManager')->willReturn($entityManager);

        $this->dispatch($envelope, $managerRegistry);
    }

    private function dispatch(Envelope $envelope, ManagerRegistry $managerRegistry): void
    {
        $nextMiddleware = $this->createMock(MiddlewareInterface::class);
        $nextMiddleware->expects(self::once())
            ->method('handle')
            ->with($envelope, self::isInstanceOf(StackInterface::class))
            ->willReturn($envelope);
        $stack = $this->createMock(StackInterface::class);
        $stack->expects(self::once())->method('next')->willReturn($nextMiddleware);

        (new SelectiveDoctrineTransactionMiddleware($managerRegistry, $this->createTransactionCoordinator()))
            ->handle($envelope, $stack);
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
}
