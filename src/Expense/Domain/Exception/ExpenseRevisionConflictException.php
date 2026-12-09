<?php

namespace App\Expense\Domain\Exception;

use RuntimeException;

final class ExpenseRevisionConflictException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The expense changed after the edit session started.');
    }
}
