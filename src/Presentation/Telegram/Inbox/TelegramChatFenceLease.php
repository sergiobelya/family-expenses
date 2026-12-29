<?php

namespace App\Presentation\Telegram\Inbox;

use App\Core\Application\Messenger\CommandFence;

final class TelegramChatFenceLease
{
    private bool $released = false;

    public function __construct(
        public readonly CommandFence $fence,
        public readonly bool $ownsLock,
    ) {}

    public function markReleased(): bool
    {
        if ($this->released) {
            return false;
        }

        $this->released = true;

        return true;
    }
}
