<?php

namespace App\Core\Infrastructure\Outbox;

final readonly class OutboxMessageType
{
    private const array LEGACY_ALIASES = [
        'App\\Currency\\Application\\RateResolution\\ResolveExchangeRateMessage' => 'rates.resolve',
    ];

    public static function canonicalize(string $messageType): string
    {
        return self::LEGACY_ALIASES[$messageType] ?? $messageType;
    }
}
