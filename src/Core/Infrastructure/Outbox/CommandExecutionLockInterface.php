<?php

namespace App\Core\Infrastructure\Outbox;

interface CommandExecutionLockInterface
{
    public function acquire(string $idempotencyKey): bool;

    public function release(string $idempotencyKey): void;
}
