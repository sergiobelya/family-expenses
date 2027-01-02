<?php

namespace App\Presentation\Telegram\Inbox;

use DateTimeImmutable;

interface TelegramPollingCheckpointStoreInterface
{
    public function getForPolling(DateTimeImmutable $now, int $quietPeriodSeconds): TelegramPollingCheckpoint;

    public function recordDelivery(int $updateId, DateTimeImmutable $receivedAt, int $quietPeriodSeconds): TelegramPollingCheckpoint;

    public function advance(): TelegramPollingCheckpoint;

    public function purgeCompletedBefore(
        DateTimeImmutable $completedBefore,
        DateTimeImmutable $quarantinedBefore,
    ): TelegramUpdateInboxCleanupResult;
}
