<?php

namespace App\Core\Infrastructure\Outbox;

use Doctrine\DBAL\Connection;

final readonly class PostgresCommandExecutionLock implements CommandExecutionLockInterface
{
    public function __construct(private Connection $connection) {}

    #[\Override]
    public function acquire(string $idempotencyKey): bool
    {
        return (int) $this->connection->fetchOne(
            'SELECT CASE WHEN pg_try_advisory_lock(hashtextextended(:resource, 0)) THEN 1 ELSE 0 END',
            ['resource' => $this->resource($idempotencyKey)],
        ) === 1;
    }

    #[\Override]
    public function release(string $idempotencyKey): void
    {
        $this->connection->fetchOne(
            'SELECT pg_advisory_unlock(hashtextextended(:resource, 0))',
            ['resource' => $this->resource($idempotencyKey)],
        );
    }

    private function resource(string $idempotencyKey): string
    {
        return 'command-execution:' . $idempotencyKey;
    }
}
