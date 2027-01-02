<?php

namespace App\Identity\Application\Query;

final readonly class UserNotificationDetails
{
    public function __construct(
        public int $telegramUserId,
        public string $language,
        public ?string $displayName = null,
    ) {}
}
