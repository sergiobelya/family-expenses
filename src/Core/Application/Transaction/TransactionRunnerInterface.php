<?php

namespace App\Core\Application\Transaction;

interface TransactionRunnerInterface
{
    public function run(callable $operation): mixed;
}
