<?php

namespace App\Tests\Unit\Presentation\Telegram\Infrastructure\Persistence\Redis;

use App\Presentation\Telegram\Infrastructure\Persistence\Redis\RedisUserInteractionStateRepository;
use App\Presentation\Telegram\Infrastructure\Persistence\Redis\RedisTelegramChatFencePublisher;
use App\Presentation\Telegram\Infrastructure\Persistence\Redis\TelegramInteractionStateRedisKeys;
use App\Core\Application\Messenger\CommandFence;
use App\Core\Application\Messenger\CommandFenceRejectedException;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Tests\Fixtures\TelegramChatFenceTestContextFactory;
use PHPUnit\Framework\TestCase;

final class RedisUserInteractionStateRepositoryTest extends TestCase
{
    public function testSetStoresSerializedStateWithDefaultTtl(): void
    {
        $state = new UserInteractionState(123, 'expense', 'amount', ['family_id' => 'family'], 456);
        $redis = new InMemoryInteractionStateRedisClient();

        $keys = new TelegramInteractionStateRedisKeys();
        $repository = $this->createRepository($redis, $keys);
        $repository->set($state);

        self::assertSame(json_encode($state->toArray(), JSON_THROW_ON_ERROR), $redis->valueFor('bot:interaction_state:123'));
        self::assertSame(86400, $redis->ttlFor('bot:interaction_state:123'));
        self::assertSame(['version' => 1, 'fence' => 1], $redis->metaFor('bot:interaction_state:meta:111'));
        self::assertSame(600, $redis->ttlFor('bot:interaction_state:meta:111'));
    }

    public function testGetRestoresSerializedState(): void
    {
        $state = new UserInteractionState(123, 'expense', 'amount', ['family_id' => 'family'], 456);
        $redis = new InMemoryInteractionStateRedisClient();
        $redis->setRaw('bot:interaction_state:123', json_encode($state->toArray(), JSON_THROW_ON_ERROR));

        self::assertEquals($state, $this->createRepository($redis)->get(123));
    }

    public function testGetReturnsNullForMissingOrInvalidState(): void
    {
        $redis = new InMemoryInteractionStateRedisClient();
        $redis->setRaw('bot:interaction_state:456', '{invalid');

        $repository = $this->createRepository($redis);

        self::assertNull($repository->get(123));

        $otherUserRepository = $this->createRepository($redis, new TelegramInteractionStateRedisKeys(), 456, 456);
        self::assertNull($otherUserRepository->get(456));
    }

    public function testClearDeletesUserStateKey(): void
    {
        $redis = new InMemoryInteractionStateRedisClient();
        $redis->setRaw('bot:interaction_state:123', 'serialized state');

        $repository = $this->createRepository($redis);
        $repository->clear(123);

        self::assertNull($redis->valueFor('bot:interaction_state:123'));
        self::assertSame(['version' => 1, 'fence' => 1], $redis->metaFor('bot:interaction_state:meta:111'));
    }

    public function testStaleFenceCannotOverwriteInteractionState(): void
    {
        $redis = new InMemoryInteractionStateRedisClient();
        $keys = new TelegramInteractionStateRedisKeys();
        $repository = $this->createRepository($redis, $keys);
        (new RedisTelegramChatFencePublisher($redis, $keys))->publish(
            new CommandFence(CommandFence::TELEGRAM_PRIVATE_CHAT, 111, 2, PHP_INT_MAX),
            600,
        );

        try {
            $repository->set(new UserInteractionState(123, 'expense', 'amount', [], 456));
            self::fail('A stale chat fence must not write interaction state.');
        } catch (CommandFenceRejectedException) {
            self::assertNull($redis->valueFor('bot:interaction_state:123'));
        }
    }

    private function createRepository(
        InMemoryInteractionStateRedisClient $redis,
        ?TelegramInteractionStateRedisKeys $keys = null,
        int $telegramUserId = 123,
        int $chatId = 111,
    ): RedisUserInteractionStateRepository {
        $keys ??= new TelegramInteractionStateRedisKeys();
        $context = TelegramChatFenceTestContextFactory::activate($redis, $telegramUserId, $chatId, $keys);

        return new RedisUserInteractionStateRepository($redis, $keys, $context, 600);
    }
}
