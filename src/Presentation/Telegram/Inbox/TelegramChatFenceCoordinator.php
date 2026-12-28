<?php

namespace App\Presentation\Telegram\Inbox;

use App\Core\Application\Messenger\CommandFence;
use App\Core\Application\Messenger\CommandFenceRejectedException;
use App\Presentation\Telegram\Interaction\TelegramChatFenceContextInterface;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Throwable;

final readonly class TelegramChatFenceCoordinator implements TelegramChatFenceCoordinatorInterface
{
    public function __construct(
        private TelegramChatFenceLockInterface $lock,
        private TelegramChatFencePublisherInterface $publisher,
        private TelegramChatFenceContextInterface $context,
        private ClockInterface $clock,
        private int $inboxLeaseSeconds,
        private int $handlerDeadlineSeconds,
        private int $fenceMetaTtlSeconds,
    ) {
        if (
            $this->inboxLeaseSeconds < 1
            || $this->handlerDeadlineSeconds < 1
            || $this->fenceMetaTtlSeconds <= $this->inboxLeaseSeconds + $this->handlerDeadlineSeconds
        ) {
            throw new InvalidArgumentException('Telegram chat fence metadata TTL must exceed the handler deadline plus inbox lease.');
        }
    }

    #[\Override]
    public function tryEnter(int $chatId, int $telegramUserId): ?TelegramChatFenceLease
    {
        if ($chatId < 1 || $telegramUserId < 1) {
            throw new InvalidArgumentException('Telegram private-chat fence identifiers must be positive.');
        }

        $activeFence = $this->context->currentFence();
        if ($activeFence !== null) {
            if (!$this->context->matches($chatId, $telegramUserId)) {
                throw new CommandFenceRejectedException('A different Telegram chat fence is already active.');
            }

            return new TelegramChatFenceLease($activeFence, false);
        }

        $token = $this->lock->tryAcquireAndIncrement($chatId);
        if ($token === null) {
            return null;
        }

        $fence = new CommandFence(
            CommandFence::TELEGRAM_PRIVATE_CHAT,
            $chatId,
            $token,
            $this->clock->now()->getTimestamp() + $this->handlerDeadlineSeconds,
        );

        try {
            $stateVersion = $this->publisher->publish($fence, $this->fenceMetaTtlSeconds);
            $this->context->begin($fence, $telegramUserId, $stateVersion);
        } catch (Throwable $exception) {
            $this->lock->release($chatId);

            throw $exception;
        }

        return new TelegramChatFenceLease($fence, true);
    }

    #[\Override]
    public function release(TelegramChatFenceLease $lease): void
    {
        if (!$lease->markReleased() || !$lease->ownsLock) {
            return;
        }

        try {
            $this->context->end();
        } finally {
            $this->lock->release($lease->fence->resourceId);
        }
    }

    #[\Override]
    public function assertActive(TelegramChatFenceLease $lease): void
    {
        $activeFence = $this->context->currentFence();
        if (
            $activeFence === null
            || $activeFence->resourceType !== $lease->fence->resourceType
            || $activeFence->resourceId !== $lease->fence->resourceId
            || $activeFence->token !== $lease->fence->token
        ) {
            throw CommandFenceRejectedException::stale();
        }
    }
}
