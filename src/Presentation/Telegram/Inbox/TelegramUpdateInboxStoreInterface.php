<?php

namespace App\Presentation\Telegram\Inbox;

interface TelegramUpdateInboxStoreInterface
{
    public function claim(int $updateId): TelegramUpdateInboxClaimResult;

    /** @param array<string, mixed>|null $replayPayload */
    public function recordFailure(
        TelegramUpdateInboxClaim $claim,
        TelegramUpdateFailureClass $failureClass,
        int $maxAttempts,
        ?array $replayPayload = null,
    ): TelegramUpdateInboxFailureResult;

    public function markProcessed(TelegramUpdateInboxClaim $claim): bool;

    /**
     * @return list<TelegramQuarantinedUpdate>
     */
    public function findQuarantined(int $limit): array;

    public function claimQuarantinedForReplay(int $updateId): ?TelegramUpdateInboxReplayClaim;

    public function discardQuarantinedPayload(int $updateId): bool;

    public function release(TelegramUpdateInboxClaim $claim): void;

    public function releaseForRetry(TelegramUpdateInboxClaim $claim): void;
}
