<?php

namespace App\Presentation\Telegram\Infrastructure\Persistence\Redis;

use App\Core\Application\Messenger\CommandFence;
use App\Core\Application\Messenger\CommandFenceMetadataKeyInterface;
use InvalidArgumentException;

final readonly class TelegramInteractionStateRedisKeys implements CommandFenceMetadataKeyInterface
{
    private const string DEFAULT_PREFIX = 'bot:interaction_state:';

    public function __construct(private string $prefix = self::DEFAULT_PREFIX)
    {
        if ($this->prefix === '') {
            throw new InvalidArgumentException('Telegram interaction-state Redis key prefix cannot be empty.');
        }
    }

    public function state(int $telegramUserId): string
    {
        return $this->prefix . $telegramUserId;
    }

    public function meta(int $chatId): string
    {
        return $this->prefix . 'meta:' . $chatId;
    }

    #[\Override]
    public function keyFor(CommandFence $fence): string
    {
        if ($fence->resourceType !== CommandFence::TELEGRAM_PRIVATE_CHAT) {
            throw new InvalidArgumentException('Unsupported Telegram interaction-state fence resource.');
        }

        return $this->meta($fence->resourceId);
    }

    public function expenseReport(string $userId, string $reportId): string
    {
        return $this->prefix
            . 'report:'
            . $userId
            . ':'
            . $reportId;
    }
}
