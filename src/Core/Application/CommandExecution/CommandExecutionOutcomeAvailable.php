<?php

namespace App\Core\Application\CommandExecution;

final readonly class CommandExecutionOutcomeAvailable
{
    public function __construct(
        public string $commandType,
        public string $idempotencyKey,
    ) {}
}
