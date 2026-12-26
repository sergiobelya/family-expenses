<?php

namespace App\Family\Domain\Exception;

use RuntimeException;

final class CannotDeactivateLastFamilyMemberException extends RuntimeException
{
    public static function create(): self
    {
        return new self('Cannot deactivate the last active family member.');
    }
}
