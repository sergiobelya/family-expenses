<?php

namespace App\Presentation\Telegram\Inbox;

interface TelegramUpdateInboxStoreInterface
{
    public function claim(int $updateId): TelegramUpdateInboxClaimResult;

    public function recordFailure(
        TelegramUpdateInboxClaim $claim,
        TelegramUpdateFailureClass $failureClass,
        int $maxAttempts,
    ): TelegramUpdateInboxFailureResult;

    public function markProcessed(TelegramUpdateInboxClaim $claim): bool;

    /**
     * @return list<TelegramQuarantinedUpdate>
     */
    public function findQuarantined(int $limit): array;

    public function release(TelegramUpdateInboxClaim $claim): void;

    public function releaseForRetry(TelegramUpdateInboxClaim $claim): void;
}
