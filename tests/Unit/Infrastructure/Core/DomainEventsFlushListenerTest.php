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
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

class DomainEventsFlushListenerTest extends TestCase
{
    public function testListenerConvertsEventsToOutboxAndAuditLog(): void
    {
        $eventBus = $this->createMock(MessageBusInterface::class);
        $eventBus->expects(self::never())->method('dispatch');
        $listener = new DomainEventsFlushListener($eventBus);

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

        $em->method('getUnitOfWork')->willReturn($uow);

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
        $eventBus = $this->createMock(MessageBusInterface::class);
        $listener = new DomainEventsFlushListener($eventBus);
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

        $eventBus->expects(self::once())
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
        $em->method('getUnitOfWork')->willReturn($uow);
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
}
