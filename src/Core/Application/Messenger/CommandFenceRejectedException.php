<?php

namespace App\Core\Application\Messenger;

use RuntimeException;

final class CommandFenceRejectedException extends RuntimeException
{
    public static function stale(): self
    {
        return new self('The command execution fence is no longer current.');
    }
}
