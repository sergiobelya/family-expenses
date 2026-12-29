<?php

namespace App\Presentation\Telegram\Inbox;

interface TelegramChatFenceLockInterface
{
    public function tryAcquireAndIncrement(int $chatId): ?int;

    public function release(int $chatId): void;
}
