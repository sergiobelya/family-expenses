<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportTelegramState;
use App\Presentation\Telegram\Flow\ExpenseReports\RedisExpenseReportTelegramStateRepository;
use App\Presentation\Telegram\Infrastructure\Persistence\Redis\RedisTelegramChatFencePublisher;
use App\Presentation\Telegram\Infrastructure\Persistence\Redis\TelegramInteractionStateRedisKeys;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use App\Core\Application\Messenger\CommandFence;
use App\Core\Application\Messenger\CommandFenceRejectedException;
use App\Tests\Fixtures\InMemoryTelegramChatFenceTestRedisClient;
use App\Tests\Fixtures\TelegramReportStateRepositoryTestFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class RedisExpenseReportTelegramStateRepositoryTest extends TestCase
{
    public function testStoresOnlyTelegramRoutingAndDeliveryState(): void
    {
        $redis = new InMemoryTelegramChatFenceTestRedisClient();
        $state = $this->state();
        $keys = new TelegramInteractionStateRedisKeys();
        $repository = TelegramReportStateRepositoryTestFactory::create($redis, $state, $keys);
        $repository->save($state);

        $payload = $redis->valueFor($keys->expenseReport((string) $state->userId, (string) $state->reportId));
        self::assertNotNull($payload);
        self::assertSame([
            'report_id',
            'family_id',
            'user_id',
            'telegram_user_id',
            'chat_id',
            'language',
            'family_name',
            'progress_message_id',
            'revision',
        ], array_keys(json_decode($payload, true, 512, JSON_THROW_ON_ERROR)));
    }

    public function testRestoresTelegramPointerAndProgressMessage(): void
    {
        $state = $this->state();
        $redis = new InMemoryTelegramChatFenceTestRedisClient();
        $repository = TelegramReportStateRepositoryTestFactory::create($redis, $state);
        $repository->save($state);

        $restored = $repository->find(
            (string) $state->reportId,
            (string) $state->userId,
        );

        self::assertNotNull($restored);
        self::assertEquals($state, $restored);
    }

    public function testStaleFenceCannotOverwriteOrDeleteReportDeliveryState(): void
    {
        $redis = new InMemoryTelegramChatFenceTestRedisClient();
        $state = $this->state();
        $keys = new TelegramInteractionStateRedisKeys();
        $repository = TelegramReportStateRepositoryTestFactory::create($redis, $state, $keys);
        $repository->save($state);
        (new RedisTelegramChatFencePublisher($redis, $keys))->publish(
            new CommandFence(CommandFence::TELEGRAM_PRIVATE_CHAT, $state->chatId, 2, PHP_INT_MAX),
            600,
        );

        try {
            $repository->save($state);
            self::fail('A stale report-delivery pointer write must be rejected.');
        } catch (CommandFenceRejectedException) {
            self::assertEquals($state, $repository->find((string) $state->reportId, (string) $state->userId));
        }

        try {
            $repository->delete((string) $state->reportId, (string) $state->userId);
            self::fail('A stale report-delivery pointer delete must be rejected.');
        } catch (CommandFenceRejectedException) {
            self::assertEquals($state, $repository->find((string) $state->reportId, (string) $state->userId));
        }
    }

    private function state(): ExpenseReportTelegramState
    {
        return new ExpenseReportTelegramState(
            ExpenseReportId::fromString(Uuid::v7()->toRfc4122()),
            FamilyId::fromString(Uuid::v7()->toRfc4122()),
            UserId::fromString(Uuid::v7()->toRfc4122()),
            123456,
            123456,
            'en',
            'Family',
            654321,
            3,
        );
    }
}
