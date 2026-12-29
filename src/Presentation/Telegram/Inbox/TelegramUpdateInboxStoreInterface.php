<?php

namespace App\Presentation\Telegram\Inbox;

interface TelegramUpdateInboxStoreInterface
{
    public function claim(int $updateId): TelegramUpdateInboxClaimResult;

    public function markProcessed(TelegramUpdateInboxClaim $claim): bool;

    public function release(TelegramUpdateInboxClaim $claim): void;

    public function releaseForRetry(TelegramUpdateInboxClaim $claim): void;
}
