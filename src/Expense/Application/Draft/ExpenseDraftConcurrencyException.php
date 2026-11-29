<?php

namespace App\Expense\Application\Draft;

use RuntimeException;

final class ExpenseDraftConcurrencyException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The expense draft was changed by another request.');
    }
}
