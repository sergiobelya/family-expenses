<?php

namespace App\Presentation\Telegram\Inbox;

interface TelegramChatFenceCoordinatorInterface
{
    public function tryEnter(int $chatId, int $telegramUserId): ?TelegramChatFenceLease;

    public function assertActive(TelegramChatFenceLease $lease): void;

    public function release(TelegramChatFenceLease $lease): void;
}
