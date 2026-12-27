<?php

namespace App\Presentation\Telegram\Inbox;

use DateTimeImmutable;
use LogicException;

final readonly class TelegramPollingCheckpoint
{
    public function __construct(
        public ?int $checkpointUpdateId,
        public int $checkpointReceiptSequence,
        public ?DateTimeImmutable $lastReceivedAt,
        public int $epoch,
        public TelegramPollingMode $mode,
        public bool $recoveryStarted = false,
        public ?int $previousCheckpointUpdateId = null,
    ) {}

    public function offset(): ?int
    {
        if ($this->mode === TelegramPollingMode::RECOVERING) {
            return null;
        }

        if ($this->checkpointUpdateId === null || $this->checkpointUpdateId === PHP_INT_MAX) {
            throw new LogicException('A normal Telegram polling checkpoint must have a usable update ID.');
        }

        return $this->checkpointUpdateId + 1;
    }
}
