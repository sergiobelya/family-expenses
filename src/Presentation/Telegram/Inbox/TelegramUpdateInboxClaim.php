<?php

namespace App\Presentation\Telegram\Inbox;

final readonly class TelegramUpdateInboxClaim
{
    public function __construct(
        public int $updateId,
        public string $claimToken,
    ) {}
}
