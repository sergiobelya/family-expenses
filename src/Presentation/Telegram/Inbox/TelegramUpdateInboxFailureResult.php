<?php

namespace App\Presentation\Telegram\Inbox;

final readonly class TelegramUpdateInboxFailureResult
{
    public function __construct(
        public int $attemptCount,
        public bool $quarantined,
    ) {}
}
