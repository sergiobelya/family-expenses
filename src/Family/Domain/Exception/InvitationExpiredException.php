<?php

namespace App\Family\Domain\Exception;

use RuntimeException;
use Throwable;

class InvitationExpiredException extends RuntimeException
{
    public static function create(?Throwable $previous = null): self
    {
        return new self('This invitation has expired.', 0, $previous);
    }
}
