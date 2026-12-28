<?php

namespace App\Tests\Fixtures;

use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportTelegramState;
use App\Presentation\Telegram\Flow\ExpenseReports\RedisExpenseReportTelegramStateRepository;
use App\Presentation\Telegram\Infrastructure\Persistence\Redis\TelegramInteractionStateRedisKeys;
use Predis\ClientInterface;

final class TelegramReportStateRepositoryTestFactory
{
    public static function create(
        ClientInterface $redis,
        ?ExpenseReportTelegramState $state = null,
        ?TelegramInteractionStateRedisKeys $keys = null,
    ): RedisExpenseReportTelegramStateRepository {
        $keys ??= new TelegramInteractionStateRedisKeys();
        $context = TelegramChatFenceTestContextFactory::activate(
            $redis,
            $state->telegramUserId ?? 123456,
            $state->chatId ?? 123456,
            $keys,
        );

        return new RedisExpenseReportTelegramStateRepository($redis, $keys, $context, 600);
    }
}
