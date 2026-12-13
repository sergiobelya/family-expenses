<?php

namespace App\Tests\Unit\Infrastructure\Core;

use App\Core\Domain\Aggregate\AggregateRoot;
use App\Core\Domain\Event\AsyncDomainEventInterface;
use App\Core\Domain\Event\AuditableEventInterface;
use App\Core\Domain\Event\DomainEventInterface;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Core\Infrastructure\Persistence\Doctrine\Entity\AuditLog;
use App\Core\Infrastructure\Persistence\Doctrine\Entity\OutboxMessage;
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
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

class DomainEventsFlushListenerTest extends TestCase
{
    public function testListenerConvertsEventsToOutboxAndAuditLog(): void
    {
        $transactionalEventBus = $this->createMock(MessageBusInterface::class);
        $afterCommitEventBus = $this->createMock(MessageBusInterface::class);
        $transactionalEventBus->expects(self::never())->method('dispatch');
        $afterCommitEventBus->expects(self::never())->method('dispatch');
        $listener = new DomainEventsFlushListener($transactionalEventBus, $afterCommitEventBus, new NullLogger());

        $familyId = Uuid::v7();
        $actorId = Uuid::v7();

        $auditableEvent = new class ($familyId, $actorId) implements AuditableEventInterface, AsyncDomainEventInterface {
            public function __construct(
                private Uuid $familyId,
                private Uuid $actorId,
            ) {}
            #[\Override]
            public function getEventName(): string
            {
                return 'family.created';
            }
            #[\Override]
            public function getOccurredAt(): DateTimeImmutable
            {
                return new DateTimeImmutable();
            }
            #[\Override]
            public function toPayload(): array
            {
                return ['name' => 'Smiths'];
            }
            #[\Override]
            public function getFamilyId(): FamilyId
            {
                return new FamilyId($this->familyId);
            }
            #[\Override]
            public function getActorUserId(): UserId
            {
                return new UserId($this->actorId);
            }
            #[\Override]
            public function getEntityType(): string
            {
                return 'family';
            }
            #[\Override]
            public function getEntityId(): string
            {
                return (string) $this->familyId;
            }
            #[\Override]
            public function getAction(): string
            {
                return 'create_family';
            }
            #[\Override]
            public function getBeforeData(): ?array
            {
                return null;
            }
            #[\Override]
            public function getAfterData(): array
            {
                return ['name' => 'Smiths'];
            }
        };

        $entity = new class ($auditableEvent) extends AggregateRoot {
            public function __construct(DomainEventInterface $event)
            {
                $this->recordEvent($event);
            }
        };

        $em = $this->createMock(EntityManagerInterface::class);
        $uow = $this->createMock(UnitOfWork::class);
        $connection = $this->createMock(Connection::class);

        $em->method('getUnitOfWork')->willReturn($uow);
        $em->method('getConnection')->willReturn($connection);

        $uow->method('getScheduledEntityInsertions')->willReturn([$entity]);
        $uow->method('getScheduledEntityUpdates')->willReturn([]);
        $uow->method('getScheduledEntityDeletions')->willReturn([]);

        $persistedEntities = [];
        $em->method('persist')->willReturnCallback(function ($persisted) use (&$persistedEntities) {
            $persistedEntities[] = $persisted;
        });

        $uow->expects($this->atLeastOnce())->method('computeChangeSet');

        $onFlushArgs = new OnFlushEventArgs($em);
        $listener->onFlush($onFlushArgs);

        $this->assertCount(2, $persistedEntities);
        $this->assertInstanceOf(AuditLog::class, $persistedEntities[0]);
        $this->assertInstanceOf(OutboxMessage::class, $persistedEntities[1]);

        $this->assertSame('create_family', $persistedEntities[0]->getAction());
        $this->assertSame('family.created', $persistedEntities[1]->getMessageType());

        // Test postFlush clears buffer
        $postFlushArgs = new PostFlushEventArgs($em);
        $listener->postFlush($postFlushArgs);
    }

    public function testListenerWritesAuditLogWithoutOutboxForSynchronousEvents(): void
    {
        $transactionalEventBus = $this->createMock(MessageBusInterface::class);
        $afterCommitEventBus = $this->createMock(MessageBusInterface::class);
        $listener = new DomainEventsFlushListener($transactionalEventBus, $afterCommitEventBus, new NullLogger());
        $familyId = Uuid::v7();

        $event = new class ($familyId) implements AuditableEventInterface {
            public function __construct(private Uuid $familyId) {}
            #[\Override]
            public function getOccurredAt(): DateTimeImmutable
            {
                return new DateTimeImmutable();
            }
            #[\Override]
            public function getFamilyId(): FamilyId
            {
                return new FamilyId($this->familyId);
            }
            #[\Override]
            public function getActorUserId(): ?UserId
            {
                return null;
            }
            #[\Override]
            public function getEntityType(): string
            {
                return 'family';
            }
            #[\Override]
            public function getEntityId(): string
            {
                return (string) $this->familyId;
            }
            #[\Override]
            public function getAction(): string
            {
                return 'family.settings_updated';
            }
            #[\Override]
            public function getBeforeData(): array
            {
                return ['name' => 'Old'];
            }
            #[\Override]
            public function getAfterData(): array
            {
                return ['name' => 'New'];
            }
        };

        $transactionalEventBus->expects(self::once())
            ->method('dispatch')
            ->with($event)
            ->willReturn(new Envelope($event));
        $afterCommitEventBus->expects(self::once())
            ->method('dispatch')
            ->with($event)
            ->willReturn(new Envelope($event));

        $entity = new class ($event) extends AggregateRoot {
            public function __construct(DomainEventInterface $event)
            {
                $this->recordEvent($event);
            }
        };

        $em = $this->createMock(EntityManagerInterface::class);
        $uow = $this->createMock(UnitOfWork::class);
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(false);
        $em->method('getUnitOfWork')->willReturn($uow);
        $em->method('getConnection')->willReturn($connection);
        $uow->method('getScheduledEntityInsertions')->willReturn([$entity]);
        $uow->method('getScheduledEntityUpdates')->willReturn([]);
        $uow->method('getScheduledEntityDeletions')->willReturn([]);

        $persistedEntities = [];
        $em->method('persist')->willReturnCallback(function ($persisted) use (&$persistedEntities): void {
            $persistedEntities[] = $persisted;
        });
        $uow->expects($this->once())->method('computeChangeSet');

        $listener->onFlush(new OnFlushEventArgs($em));

        self::assertCount(1, $persistedEntities);
        self::assertInstanceOf(AuditLog::class, $persistedEntities[0]);

        $listener->postFlush(new PostFlushEventArgs($em));
    }

    public function testAfterCommitDispatchWaitsUntilTheOutermostCommit(): void
    {
        $event = $this->createDomainEvent();
        $transactionalEventBus = $this->createMock(MessageBusInterface::class);
        $transactionalEventBus->expects(self::once())
            ->method('dispatch')
            ->with($event)
            ->willReturn(new Envelope($event));
        $afterCommitDispatches = 0;
        $transactionActive = true;
        $afterCommitEventBus = $this->createMock(MessageBusInterface::class);
        $afterCommitEventBus->expects(self::once())
            ->method('dispatch')
            ->with($event)
            ->willReturnCallback(static function (DomainEventInterface $dispatchedEvent) use (&$afterCommitDispatches): Envelope {
                ++$afterCommitDispatches;

                return new Envelope($dispatchedEvent);
            });
        $listener = new DomainEventsFlushListener($transactionalEventBus, $afterCommitEventBus, new NullLogger());
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturnCallback(static function () use (&$transactionActive): bool {
            return $transactionActive;
        });
        $entityManager = $this->createEntityManagerWithEvent($event, $connection);

        $listener->onFlush(new OnFlushEventArgs($entityManager));
        $listener->postFlush(new PostFlushEventArgs($entityManager));
        self::assertSame(0, $afterCommitDispatches);

        $transactionActive = false;
        $listener->dispatchPending($connection);
        self::assertSame(1, $afterCommitDispatches);
    }

    public function testAfterCommitListenerFailureIsLoggedAndNotPropagated(): void
    {
        $event = $this->createDomainEvent();
        $transactionalEventBus = $this->createMock(MessageBusInterface::class);
        $transactionalEventBus->expects(self::once())->method('dispatch')->willReturn(new Envelope($event));
        $afterCommitEventBus = $this->createMock(MessageBusInterface::class);
        $afterCommitEventBus->expects(self::once())
            ->method('dispatch')
            ->willThrowException(new \RuntimeException('listener failed'));
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with('After-commit domain event listener failed.', self::callback(
                static fn(array $context): bool => $context['event'] === $event::class
                    && $context['exception'] instanceof \RuntimeException,
            ));
        $listener = new DomainEventsFlushListener($transactionalEventBus, $afterCommitEventBus, $logger);
        $transactionActive = false;
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturnCallback(static function () use (&$transactionActive): bool {
            return $transactionActive;
        });
        $connection->expects(self::once())->method('beginTransaction')->willReturnCallback(
            static function () use (&$transactionActive): void {
                $transactionActive = true;
            },
        );
        $connection->expects(self::once())->method('commit')->willReturnCallback(
            static function () use (&$transactionActive): void {
                $transactionActive = false;
            },
        );
        $connection->expects(self::never())->method('rollBack');
        $entityManager = $this->createEntityManagerWithEvent($event, $connection);

        $coordinator = new DomainEventTransactionCoordinator($listener, 10);
        $coordinator->beginTransaction($connection);
        $listener->onFlush(new OnFlushEventArgs($entityManager));
        $listener->postFlush(new PostFlushEventArgs($entityManager));
        $coordinator->commit($connection);
        self::assertFalse($transactionActive);
    }

    public function testResetDiscardsBufferedAfterCommitEvents(): void
    {
        $event = $this->createDomainEvent();
        $transactionalEventBus = $this->createMock(MessageBusInterface::class);
        $transactionalEventBus->expects(self::once())->method('dispatch')->willReturn(new Envelope($event));
        $afterCommitEventBus = $this->createMock(MessageBusInterface::class);
        $afterCommitEventBus->expects(self::never())->method('dispatch');
        $listener = new DomainEventsFlushListener($transactionalEventBus, $afterCommitEventBus, new NullLogger());
        $transactionActive = true;
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturnCallback(static function () use (&$transactionActive): bool {
            return $transactionActive;
        });
        $entityManager = $this->createEntityManagerWithEvent($event, $connection);

        $listener->onFlush(new OnFlushEventArgs($entityManager));
        $listener->postFlush(new PostFlushEventArgs($entityManager));
        $listener->reset();

        $transactionActive = false;
        $listener->dispatchPending($connection);
    }

    private function createEntityManagerWithEvent(DomainEventInterface $event, Connection $connection): EntityManagerInterface
    {
        $entity = new class ($event) extends AggregateRoot {
            public function __construct(DomainEventInterface $event)
            {
                $this->recordEvent($event);
            }
        };
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $unitOfWork = $this->createMock(UnitOfWork::class);
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);
        $entityManager->method('getConnection')->willReturn($connection);
        $unitOfWork->method('getScheduledEntityInsertions')->willReturn([$entity]);
        $unitOfWork->method('getScheduledEntityUpdates')->willReturn([]);
        $unitOfWork->method('getScheduledEntityDeletions')->willReturn([]);

        return $entityManager;
    }

    private function createDomainEvent(): DomainEventInterface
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
