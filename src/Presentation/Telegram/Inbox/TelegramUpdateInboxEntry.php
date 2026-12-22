<?php

namespace App\Presentation\Telegram\Inbox;

use DateTimeImmutable;

final readonly class TelegramUpdateInboxEntry
{
    public function __construct(
        public int $updateId,
        public DateTimeImmutable $receivedAt,
        public ?DateTimeImmutable $processedAt,
    ) {}
}
