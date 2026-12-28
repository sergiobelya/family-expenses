<?php

namespace App\Tests\Fixtures;

use App\Core\Application\Messenger\CommandFence;
use App\Presentation\Telegram\Infrastructure\Persistence\Redis\RedisTelegramChatFencePublisher;
use App\Presentation\Telegram\Infrastructure\Persistence\Redis\TelegramInteractionStateRedisKeys;
use App\Presentation\Telegram\Interaction\TelegramChatFenceContext;
use Predis\ClientInterface;
use Symfony\Component\Clock\NativeClock;

final class TelegramChatFenceTestContextFactory
{
    public static function activate(
        ClientInterface $redis,
        int $telegramUserId = 123456,
        int $chatId = 111,
        ?TelegramInteractionStateRedisKeys $keys = null,
    ): TelegramChatFenceContext {
        $keys ??= new TelegramInteractionStateRedisKeys();
        $context = new TelegramChatFenceContext(new NativeClock('UTC'));
        $fence = new CommandFence(
            CommandFence::TELEGRAM_PRIVATE_CHAT,
            $chatId,
            1,
            PHP_INT_MAX,
        );
        $stateVersion = (new RedisTelegramChatFencePublisher($redis, $keys))->publish($fence, 600);
        $context->begin($fence, $telegramUserId, $stateVersion);

        return $context;
    }
}
