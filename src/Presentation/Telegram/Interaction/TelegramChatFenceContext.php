<?php

namespace App\Presentation\Telegram\Interaction;

use App\Core\Application\Messenger\CommandFence;
use App\Core\Application\Messenger\CommandFenceRejectedException;
use LogicException;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Service\ResetInterface;

final class TelegramChatFenceContext implements TelegramChatFenceContextInterface, ResetInterface
{
    private ?CommandFence $fence = null;

    private ?int $telegramUserId = null;

    private ?int $stateVersion = null;

    public function __construct(private readonly ClockInterface $clock) {}

    #[\Override]
    public function currentFence(): ?CommandFence
    {
        if ($this->fence !== null && $this->fence->deadlineAt <= $this->clock->now()->getTimestamp()) {
            throw CommandFenceRejectedException::stale();
        }

        return $this->fence;
    }

    #[\Override]
    public function begin(CommandFence $fence, int $telegramUserId, int $stateVersion): void
    {
        if (
            $this->fence !== null
            || $fence->resourceType !== CommandFence::TELEGRAM_PRIVATE_CHAT
            || $telegramUserId < 1
            || $stateVersion < 0
        ) {
            throw new LogicException('The Telegram chat fence context cannot be initialized with these values.');
        }

        $this->fence = $fence;
        $this->telegramUserId = $telegramUserId;
        $this->stateVersion = $stateVersion;
    }

    #[\Override]
    public function end(): void
    {
        $this->fence = null;
        $this->telegramUserId = null;
        $this->stateVersion = null;
    }

    #[\Override]
    public function isActive(): bool
    {
        return $this->currentFence() !== null;
    }

    #[\Override]
    public function telegramUserId(): int
    {
        if ($this->currentFence() === null || $this->telegramUserId === null) {
            throw new LogicException('Telegram chat fence context is not active.');
        }

        return $this->telegramUserId;
    }

    #[\Override]
    public function matches(int $chatId, int $telegramUserId): bool
    {
        $fence = $this->currentFence();

        return $fence !== null
            && $fence->resourceId === $chatId
            && $this->telegramUserId === $telegramUserId;
    }

    #[\Override]
    public function currentStateVersion(): int
    {
        $this->assertActive();

        return $this->stateVersion
            ?? throw new LogicException('Read Telegram interaction state before writing it.');
    }

    #[\Override]
    public function observeStateVersion(int $stateVersion): void
    {
        $this->assertActive();
        if ($stateVersion < 0) {
            throw new LogicException('A Telegram interaction state version cannot be negative.');
        }

        $this->stateVersion = $stateVersion;
    }

    #[\Override]
    public function advanceStateVersion(int $expectedVersion, int $nextVersion): void
    {
        $this->assertActive();
        if ($this->stateVersion !== $expectedVersion || $nextVersion !== $expectedVersion + 1) {
            throw new LogicException('The Telegram interaction state version advanced unexpectedly.');
        }

        $this->stateVersion = $nextVersion;
    }

    #[\Override]
    public function reset(): void
    {
        $this->end();
    }

    private function assertActive(): void
    {
        if ($this->currentFence() === null) {
            throw new LogicException('Interaction state version access requires an active chat fence.');
        }
    }
}
