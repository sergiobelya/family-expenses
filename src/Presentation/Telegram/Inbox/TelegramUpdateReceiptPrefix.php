<?php

namespace App\Presentation\Telegram\Inbox;

final readonly class TelegramUpdateReceiptPrefix
{
    public function __construct(
        public int $sequence,
        public ?int $updateId,
        public bool $containsCurrentEpoch,
    ) {}
}
