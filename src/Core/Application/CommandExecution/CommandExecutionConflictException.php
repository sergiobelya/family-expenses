<?php

namespace App\Core\Application\CommandExecution;

use RuntimeException;

final class CommandExecutionConflictException extends RuntimeException
{
    public static function forMismatchedRequest(): self
    {
        return new self('Idempotency key was already used for a different command request.');
    }

    public static function forFinalOutcome(): self
    {
        return new self('Command execution already has a different final outcome.');
    }

    public static function forPendingDelivery(): self
    {
        return new self('A command execution cannot be marked delivered before it completes.');
    }
}
