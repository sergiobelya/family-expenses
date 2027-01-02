<?php

namespace App\Presentation\Telegram\Inbox;

final readonly class TelegramUpdateInboxCleanupResult
{
    public function __construct(
        public int $inboxRowsDeleted,
        public int $receiptsDeleted,
        public int $quarantinedRowsDeleted,
        public int $replayPayloadsDeleted = 0,
    ) {}
}
