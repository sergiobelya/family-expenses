<?php

namespace App\Core\Application\CommandExecution;

final readonly class CommandExecutionStartResult
{
    public function __construct(
        public CommandExecution $execution,
        public bool $created,
    ) {}
}
