<?php

namespace App\Tests\Unit\Core\Infrastructure\Persistence\Doctrine\Transaction;

use App\Core\Domain\Aggregate\AggregateRoot;
use App\Core\Domain\Event\DomainEventInterface;
use App\Core\Infrastructure\Persistence\Doctrine\Listener\DomainEventsFlushListener;
use App\Core\Infrastructure\Persistence\Doctrine\Transaction\DomainEventTransactionCoordinator;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class DomainEventTransactionCoordinatorTest extends TestCase
{
    public function testNestedCommitsDispatchAfterCommitOnlyAtTheOutermostBoundary(): void
    {
        $event = $this->createEvent();
        $transactionalBus = $this->createMock(MessageBusInterface::class);
        $transactionalBus->expects(self::once())->method('dispatch')->willReturn(new Envelope($event));
        $afterCommitDispatches = 0;
        $afterCommitBus = $this->createMock(MessageBusInterface::class);
        $afterCommitBus->expects(self::once())
            ->method('dispatch')
            ->willReturnCallback(static function (DomainEventInterface $dispatchedEvent) use (&$afterCommitDispatches): Envelope {
                ++$afterCommitDispatches;

                return new Envelope($dispatchedEvent);
            });
        $listener = new DomainEventsFlushListener($transactionalBus, $afterCommitBus, new NullLogger());
        $transactionActive = true;
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturnCallback(static function () use (&$transactionActive): bool {
            return $transactionActive;
        });
        $entityManager = $this->createEntityManager($event, $connection);
        $listener->onFlush(new OnFlushEventArgs($entityManager));
        $listener->postFlush(new PostFlushEventArgs($entityManager));

        $commitCount = 0;
        $connection->expects(self::exactly(2))->method('commit')->willReturnCallback(
            static function () use (&$transactionActive, &$commitCount): void {
                ++$commitCount;
                if ($commitCount === 2) {
                    $transactionActive = false;
                }
            },
        );
        $coordinator = new DomainEventTransactionCoordinator($listener, 10);

        $coordinator->commit($connection);
        self::assertSame(0, $afterCommitDispatches);

        $coordinator->commit($connection);
        self::assertSame(1, $afterCommitDispatches);
    }

    public function testNestedRollbackDiscardsOnlyEventsFromTheRolledBackScope(): void
    {
        $outerEvent = $this->createEvent();
        $innerEvent = $this->createEvent();
        $transactionalBus = $this->createMock(MessageBusInterface::class);
        $transactionalBus->expects(self::exactly(2))
            ->method('dispatch')
            ->willReturnCallback(static fn(DomainEventInterface $event): Envelope => new Envelope($event));
        $afterCommitBus = $this->createMock(MessageBusInterface::class);
        $afterCommitBus->expects(self::once())
            ->method('dispatch')
            ->with($outerEvent)
            ->willReturn(new Envelope($outerEvent));
        $listener = new DomainEventsFlushListener($transactionalBus, $afterCommitBus, new NullLogger());
        $transactionActive = false;
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturnCallback(static function () use (&$transactionActive): bool {
            return $transactionActive;
        });
        $connection->expects(self::exactly(2))->method('beginTransaction')->willReturnCallback(
            static function () use (&$transactionActive): void {
                $transactionActive = true;
            },
        );
        $connection->expects(self::once())->method('rollBack')->willReturnCallback(
            static function () use (&$transactionActive): void {
                $transactionActive = true;
            },
        );
        $connection->expects(self::once())->method('commit')->willReturnCallback(
            static function () use (&$transactionActive): void {
                $transactionActive = false;
            },
        );
        $coordinator = new DomainEventTransactionCoordinator($listener, 10);

        $coordinator->beginTransaction($connection);
        $outerEntityManager = $this->createEntityManager($outerEvent, $connection);
        $listener->onFlush(new OnFlushEventArgs($outerEntityManager));
        $listener->postFlush(new PostFlushEventArgs($outerEntityManager));

        $coordinator->beginTransaction($connection);
        $innerEntityManager = $this->createEntityManager($innerEvent, $connection);
        $listener->onFlush(new OnFlushEventArgs($innerEntityManager));
        $listener->postFlush(new PostFlushEventArgs($innerEntityManager));
        $coordinator->rollBack($connection);

        $coordinator->commit($connection);
        self::assertFalse($transactionActive);
    }

    public function testRollbackDiscardsBufferedAfterCommitEvents(): void
    {
        $event = $this->createEvent();
        $transactionalBus = $this->createMock(MessageBusInterface::class);
        $transactionalBus->expects(self::once())->method('dispatch')->willReturn(new Envelope($event));
        $afterCommitBus = $this->createMock(MessageBusInterface::class);
        $afterCommitBus->expects(self::never())->method('dispatch');
        $listener = new DomainEventsFlushListener($transactionalBus, $afterCommitBus, new NullLogger());
        $transactionActive = true;
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturnCallback(static function () use (&$transactionActive): bool {
            return $transactionActive;
        });
        $connection->expects(self::once())->method('rollBack')->willReturnCallback(
            static function () use (&$transactionActive): void {
                $transactionActive = false;
            },
        );
        $entityManager = $this->createEntityManager($event, $connection);
        $listener->onFlush(new OnFlushEventArgs($entityManager));
        $listener->postFlush(new PostFlushEventArgs($entityManager));

        $coordinator = new DomainEventTransactionCoordinator($listener, 10);
        $coordinator->rollBack($connection);
        $listener->dispatchPending($connection);
    }

    public function testFollowUpFlushLimitFailsTheTransaction(): void
    {
        $events = [$this->createEvent(), $this->createEvent(), $this->createEvent()];
        $entities = array_map(fn(DomainEventInterface $event) => $this->createAggregate($event), $events);
        $currentEntity = 0;
        $transactionalBus = $this->createMock(MessageBusInterface::class);
        $transactionalBus->expects(self::exactly(3))->method('dispatch')->willReturnCallback(
            static fn(DomainEventInterface $event): Envelope => new Envelope($event),
        );
        $afterCommitBus = $this->createMock(MessageBusInterface::class);
        $afterCommitBus->expects(self::never())->method('dispatch');
        $listener = new DomainEventsFlushListener($transactionalBus, $afterCommitBus, new NullLogger());
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $unitOfWork = $this->createMock(UnitOfWork::class);
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);
        $entityManager->method('getConnection')->willReturn($connection);
        $unitOfWork->method('getScheduledEntityInsertions')->willReturnCallback(
            static function () use (&$currentEntity, $entities): array {
                return [$entities[$currentEntity]];
            },
        );
        $unitOfWork->method('getScheduledEntityUpdates')->willReturn([]);
        $unitOfWork->method('getScheduledEntityDeletions')->willReturn([]);
        $entityManager->expects(self::exactly(2))->method('flush')->willReturnCallback(
            function () use (&$currentEntity, $entityManager, $listener): void {
                ++$currentEntity;
                $listener->onFlush(new OnFlushEventArgs($entityManager));
                $listener->postFlush(new PostFlushEventArgs($entityManager));
            },
        );
        $listener->onFlush(new OnFlushEventArgs($entityManager));
        $listener->postFlush(new PostFlushEventArgs($entityManager));

        $coordinator = new DomainEventTransactionCoordinator($listener, 2);
        try {
            $coordinator->flushAfterInTransactionEvents($entityManager, 0);
            self::fail('Expected the follow-up flush limit to be enforced.');
        } catch (RuntimeException $exception) {
            self::assertSame('Domain event follow-up flush depth limit exceeded.', $exception->getMessage());
        }
    }

    private function createEntityManager(DomainEventInterface $event, Connection $connection): EntityManagerInterface
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $unitOfWork = $this->createMock(UnitOfWork::class);
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);
        $entityManager->method('getConnection')->willReturn($connection);
        $unitOfWork->method('getScheduledEntityInsertions')->willReturn([$this->createAggregate($event)]);
        $unitOfWork->method('getScheduledEntityUpdates')->willReturn([]);
        $unitOfWork->method('getScheduledEntityDeletions')->willReturn([]);

        return $entityManager;
    }

    private function createAggregate(DomainEventInterface $event): AggregateRoot
    {
        return new class ($event) extends AggregateRoot {
            public function __construct(DomainEventInterface $event)
            {
                $this->recordEvent($event);
            }
        };
    }

    private function createEvent(): DomainEventInterface
    {
        return new class implements DomainEventInterface {
            #[\Override]
            public function getOccurredAt(): DateTimeImmutable
            {
                return new DateTimeImmutable();
            }
        };
    }
}
