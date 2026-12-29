<?php

namespace App\Presentation\Telegram\Interaction;

use App\Core\Application\Messenger\CommandFence;
use App\Core\Application\Messenger\CommandFenceContextInterface;

interface TelegramChatFenceContextInterface extends CommandFenceContextInterface
{
    public function begin(CommandFence $fence, int $telegramUserId, int $stateVersion): void;

    public function end(): void;

    public function isActive(): bool;

    public function telegramUserId(): int;

    public function matches(int $chatId, int $telegramUserId): bool;
}
