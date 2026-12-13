<?php

namespace App\Core\Infrastructure\Persistence\Doctrine\Listener;

use App\Core\Domain\Aggregate\ContainsDomainEventsInterface;
use App\Core\Domain\Event\AsyncDomainEventInterface;
use App\Core\Domain\Event\AuditableEventInterface;
use App\Core\Domain\Event\DomainEventInterface;
use App\Core\Infrastructure\Persistence\Doctrine\Entity\AuditLog;
use App\Core\Infrastructure\Persistence\Doctrine\Entity\OutboxMessage;
use App\Core\Infrastructure\Outbox\OutboxMessageStatus;
use Doctrine\DBAL\Connection;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Service\ResetInterface;
use Psr\Log\LoggerInterface;
use Throwable;

#[AsDoctrineListener(event: Events::onFlush, priority: 100)]
#[AsDoctrineListener(event: Events::postFlush, priority: -100)]
final class DomainEventsFlushListener implements ResetInterface
{
    /** @var DomainEventInterface[] */
    private array $eventsToDispatch = [];

    /** @var DomainEventInterface[] */
    private array $eventsPendingAfterCommit = [];

    private int $transactionalDispatchedEventCount = 0;

    public function __construct(
        #[Target('event.transactional.bus')]
        private readonly MessageBusInterface $transactionalEventBus,
        #[Target('event.bus')]
        private readonly MessageBusInterface $afterCommitEventBus,
        private readonly LoggerInterface $logger,
    ) {}

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();

        $entities = array_merge(
            $uow->getScheduledEntityInsertions(),
            $uow->getScheduledEntityUpdates(),
            $uow->getScheduledEntityDeletions(),
        );

        foreach ($entities as $entity) {
            if (!$entity instanceof ContainsDomainEventsInterface) {
                continue;
            }

            foreach ($entity->releaseEvents() as $event) {
                if ($event instanceof AuditableEventInterface) {
                    $auditLog = new AuditLog(
                        entityType: $event->getEntityType(),
                        entityId: $event->getEntityId(),
                        action: $event->getAction(),
                        familyId: $event->getFamilyId()?->toUuid(),
                        actorUserId: $event->getActorUserId()?->toUuid(),
                        beforeData: $event->getBeforeData(),
                        afterData: $event->getAfterData(),
                        now: $event->getOccurredAt(),
                    );
                    $em->persist($auditLog);
                    $uow->computeChangeSet($em->getClassMetadata(AuditLog::class), $auditLog);
                }

                if ($event instanceof AsyncDomainEventInterface) {
                    $outboxMessage = new OutboxMessage(
                        messageType: $event->getEventName(),
                        payload: $event->toPayload(),
                        status: OutboxMessageStatus::PENDING,
                        now: $event->getOccurredAt(),
                    );
                    $em->persist($outboxMessage);
                    $uow->computeChangeSet($em->getClassMetadata(OutboxMessage::class), $outboxMessage);
                    continue;
                }

                $this->eventsToDispatch[] = $event;
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $connection = $args->getObjectManager()->getConnection();
        $events = $this->eventsToDispatch;
        $this->eventsToDispatch = [];

        foreach ($events as $event) {
            $this->transactionalEventBus->dispatch($event);
            ++$this->transactionalDispatchedEventCount;
            $this->eventsPendingAfterCommit[] = $event;
        }

        $this->dispatchPending($connection);
    }

    public function getDispatchedEventCount(): int
    {
        return $this->transactionalDispatchedEventCount;
    }

    public function dispatchPending(Connection $connection): void
    {
        if ($connection->isTransactionActive()) {
            return;
        }

        $events = $this->eventsPendingAfterCommit;
        $this->eventsPendingAfterCommit = [];

        foreach ($events as $event) {
            try {
                $this->afterCommitEventBus->dispatch($event);
            } catch (Throwable $exception) {
                $this->logger->error('After-commit domain event listener failed.', [
                    'event' => $event::class,
                    'exception' => $exception,
                ]);
            }
        }
    }

    public function discardPending(): void
    {
        $this->eventsToDispatch = [];
        $this->eventsPendingAfterCommit = [];
    }

    /**
     * @return array{queued: int, afterCommit: int}
     */
    public function createCheckpoint(): array
    {
        return [
            'queued' => count($this->eventsToDispatch),
            'afterCommit' => count($this->eventsPendingAfterCommit),
        ];
    }

    /**
     * @param array{queued: int, afterCommit: int} $checkpoint
     */
    public function restoreCheckpoint(array $checkpoint): void
    {
        $this->eventsToDispatch = array_slice($this->eventsToDispatch, 0, $checkpoint['queued']);
        $this->eventsPendingAfterCommit = array_slice($this->eventsPendingAfterCommit, 0, $checkpoint['afterCommit']);
    }

    #[\Override]
    public function reset(): void
    {
        $this->discardPending();
        $this->transactionalDispatchedEventCount = 0;
    }
}
