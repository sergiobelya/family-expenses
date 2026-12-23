<?php

namespace App\Presentation\Telegram\Inbox;

interface TelegramUpdateInboxStoreInterface
{
    public function recordIfUnprocessed(int $updateId): bool;

    public function markProcessed(int $updateId): void;

    public function getLatestReceivedUpdate(): ?TelegramUpdateInboxEntry;
}
