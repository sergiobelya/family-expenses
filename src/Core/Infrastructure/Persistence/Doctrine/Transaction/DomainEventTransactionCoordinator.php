<?php

namespace App\Core\Infrastructure\Persistence\Doctrine\Transaction;

use App\Core\Infrastructure\Persistence\Doctrine\Listener\DomainEventsFlushListener;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

final class DomainEventTransactionCoordinator implements ResetInterface
{
    /** @var array<int, list<array{queued: int, afterCommit: int}>> */
    private array $transactionCheckpoints = [];

    public function __construct(
        private DomainEventsFlushListener $domainEventsFlushListener,
        #[Autowire('%app.domain_event.max_follow_up_flushes%')]
        private int $maxFollowUpFlushes,
    ) {
        if ($this->maxFollowUpFlushes < 1) {
            throw new InvalidArgumentException('The domain event follow-up flush limit must be positive.');
        }
    }

    public function beginTransaction(Connection $connection): void
    {
        $connection->beginTransaction();
        $this->transactionCheckpoints[spl_object_id($connection)][] = $this->domainEventsFlushListener->createCheckpoint();
    }

    public function commit(Connection $connection): void
    {
        $connection->commit();
        $this->popTransactionCheckpoint($connection);
        $this->domainEventsFlushListener->dispatchPending($connection);
    }

    public function rollBack(Connection $connection): void
    {
        $key = spl_object_id($connection);
        $checkpoints = $this->transactionCheckpoints[$key] ?? [];
        $checkpoint = $checkpoints === [] ? null : $checkpoints[array_key_last($checkpoints)];

        try {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        } finally {
            if ($checkpoint === null) {
                $this->domainEventsFlushListener->discardPending();
            } else {
                $this->popTransactionCheckpoint($connection);
                $this->domainEventsFlushListener->restoreCheckpoint($checkpoint);
            }
        }
    }

    public function getDispatchedEventCount(): int
    {
        return $this->domainEventsFlushListener->getDispatchedEventCount();
    }

    public function flushAfterInTransactionEvents(EntityManagerInterface $entityManager, int $dispatchedEventCount): void
    {
        $followUpFlushes = 0;

        while ($this->domainEventsFlushListener->getDispatchedEventCount() > $dispatchedEventCount) {
            if ($followUpFlushes >= $this->maxFollowUpFlushes) {
                throw new RuntimeException('Domain event follow-up flush depth limit exceeded.');
            }

            $dispatchedEventCount = $this->domainEventsFlushListener->getDispatchedEventCount();
            $entityManager->flush();
            ++$followUpFlushes;
        }
    }

    private function popTransactionCheckpoint(Connection $connection): void
    {
        $key = spl_object_id($connection);
        if (!isset($this->transactionCheckpoints[$key])) {
            return;
        }

        array_pop($this->transactionCheckpoints[$key]);
        if ($this->transactionCheckpoints[$key] === []) {
            unset($this->transactionCheckpoints[$key]);
        }
    }

    #[\Override]
    public function reset(): void
    {
        $this->transactionCheckpoints = [];
    }
}
