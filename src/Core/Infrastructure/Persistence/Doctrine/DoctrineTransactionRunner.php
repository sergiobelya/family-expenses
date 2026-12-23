<?php

namespace App\Core\Infrastructure\Persistence\Doctrine;

use App\Core\Application\Transaction\TransactionRunnerInterface;
use Doctrine\DBAL\Connection;

final readonly class DoctrineTransactionRunner implements TransactionRunnerInterface
{
    public function __construct(private Connection $connection) {}

    #[\Override]
    public function run(callable $operation): mixed
    {
        return $this->connection->transactional(
            static fn(Connection $connection): mixed => $operation(),
        );
    }
}
