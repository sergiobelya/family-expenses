<?php

namespace App\Core\Application\Transaction;

/**
 * Runs a DBAL-backed database operation inside a transaction.
 *
 * This contract covers DBAL operations only. Pending ORM UnitOfWork changes and domain-event handling are outside its
 * scope; callers must not rely on them being committed or dispatched as part of this operation.
 */
interface TransactionRunnerInterface
{
    public function run(callable $operation): mixed;
}
