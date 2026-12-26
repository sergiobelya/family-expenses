<?php

namespace App\Family\Domain\Exception;

use RuntimeException;

final class FamilyMemberNotFoundException extends RuntimeException
{
    public static function create(): self
    {
        return new self('Active family member was not found.');
    }
}
