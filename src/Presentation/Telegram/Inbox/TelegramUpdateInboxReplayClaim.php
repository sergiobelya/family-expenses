<?php

namespace App\Presentation\Telegram\Inbox;

final readonly class TelegramUpdateInboxReplayClaim
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public TelegramUpdateInboxClaim $claim,
        public array $payload,
    ) {}
}
