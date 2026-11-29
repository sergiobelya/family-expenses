<?php

namespace App\Expense\Domain\Exception;

use RuntimeException;

final class ExpenseSaveAttemptConflictException extends RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('Expense save attempt conflicts with its immutable snapshot.', 0, $previous);
    }
}
