<?php

namespace App\Core\Application\CommandExecution;

use RuntimeException;

final class CommandExecutionNotFoundException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Command execution was not found.');
    }
}
