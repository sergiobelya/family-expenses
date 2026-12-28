<?php

namespace App\Tests\Fixtures;

use App\Core\Application\Messenger\CommandFence;
use App\Core\Application\Messenger\CommandFenceRejectedException;
use App\Presentation\Telegram\Inbox\TelegramChatFenceCoordinatorInterface;
use App\Presentation\Telegram\Inbox\TelegramChatFenceLease;

final class InMemoryTelegramChatFenceCoordinator implements TelegramChatFenceCoordinatorInterface
{
    /** @var array<int, int> */
    private array $active = [];

    #[\Override]
    public function tryEnter(int $chatId, int $telegramUserId): ?TelegramChatFenceLease
    {
        if (isset($this->active[$chatId])) {
            return null;
        }

        $token = 1;
        $this->active[$chatId] = $token;

        return new TelegramChatFenceLease(
            new CommandFence(CommandFence::TELEGRAM_PRIVATE_CHAT, $chatId, $token, PHP_INT_MAX),
            true,
        );
    }

    #[\Override]
    public function assertActive(TelegramChatFenceLease $lease): void
    {
        if (($this->active[$lease->fence->resourceId] ?? null) !== $lease->fence->token) {
            throw CommandFenceRejectedException::stale();
        }
    }

    #[\Override]
    public function release(TelegramChatFenceLease $lease): void
    {
        if ($lease->markReleased() && $lease->ownsLock) {
            unset($this->active[$lease->fence->resourceId]);
        }
    }
}
