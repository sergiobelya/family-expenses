<?php

namespace App\Presentation\Telegram;

use InvalidArgumentException;

final readonly class TelegramUpdateIdempotencyKey
{
    public static function forUpdate(int $updateId, string $purpose): string
    {
        if ($updateId < 1 || preg_match('/\A[a-z0-9][a-z0-9._-]{0,47}\z/', $purpose) !== 1) {
            throw new InvalidArgumentException('Invalid Telegram update idempotency key input.');
        }

        return sprintf('telegram-update:%d:%s', $updateId, $purpose);
    }

    public static function tokenForUpdate(int $updateId, string $purpose): string
    {
        return substr(hash('sha256', self::forUpdate($updateId, $purpose)), 0, 32);
    }
}
