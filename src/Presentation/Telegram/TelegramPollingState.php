<?php

namespace App\Presentation\Telegram;

use DateTimeImmutable;

final class TelegramPollingState
{
    private const int QUIET_PERIOD_SECONDS = 5 * 24 * 60 * 60;

    private ?int $offset;

    private ?DateTimeImmutable $lastReceivedAt;

    private bool $recoveringWithoutOffset = false;

    public function __construct(?int $initialOffset, ?DateTimeImmutable $lastReceivedAt)
    {
        $this->lastReceivedAt = $lastReceivedAt;
        $this->offset = $initialOffset;
    }

    public function nextOffset(DateTimeImmutable $now): ?int
    {
        if (
            !$this->recoveringWithoutOffset
            && $this->lastReceivedAt !== null
            && $now->getTimestamp() - $this->lastReceivedAt->getTimestamp() >= self::QUIET_PERIOD_SECONDS
        ) {
            $this->recoveringWithoutOffset = true;
            $this->offset = null;
        }

        return $this->recoveringWithoutOffset ? null : $this->offset;
    }

    public function markProcessed(int $updateId, DateTimeImmutable $processedAt): void
    {
        $this->offset = $updateId + 1;
        $this->lastReceivedAt = $processedAt;
        $this->recoveringWithoutOffset = false;
    }
}
