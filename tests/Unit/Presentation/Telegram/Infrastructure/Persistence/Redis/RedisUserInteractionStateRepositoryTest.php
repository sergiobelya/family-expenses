<?php

namespace App\Tests\Unit\Presentation\Telegram\Infrastructure\Persistence\Redis;

use App\Presentation\Telegram\Infrastructure\Persistence\Redis\RedisUserInteractionStateRepository;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use PHPUnit\Framework\TestCase;

final class RedisUserInteractionStateRepositoryTest extends TestCase
{
    public function testSetStoresSerializedStateWithDefaultTtl(): void
    {
        $state = new UserInteractionState(123, 'expense', 'amount', ['family_id' => 'family'], 456);
        $redis = new InMemoryInteractionStateRedisClient();

        (new RedisUserInteractionStateRepository($redis))->set($state);

        self::assertSame(json_encode($state->toArray(), JSON_THROW_ON_ERROR), $redis->valueFor('bot:interaction_state:123'));
        self::assertSame(86400, $redis->ttlFor('bot:interaction_state:123'));
    }

    public function testGetRestoresSerializedState(): void
    {
        $state = new UserInteractionState(123, 'expense', 'amount', ['family_id' => 'family'], 456);
        $redis = new InMemoryInteractionStateRedisClient();
        $redis->setRaw('bot:interaction_state:123', json_encode($state->toArray(), JSON_THROW_ON_ERROR));

        self::assertEquals($state, (new RedisUserInteractionStateRepository($redis))->get(123));
    }

    public function testGetReturnsNullForMissingOrInvalidState(): void
    {
        $redis = new InMemoryInteractionStateRedisClient();
        $redis->setRaw('bot:interaction_state:456', '{invalid');

        $repository = new RedisUserInteractionStateRepository($redis);

        self::assertNull($repository->get(123));
        self::assertNull($repository->get(456));
    }

    public function testClearDeletesUserStateKey(): void
    {
        $redis = new InMemoryInteractionStateRedisClient();
        $redis->setRaw('bot:interaction_state:123', 'serialized state');

        (new RedisUserInteractionStateRepository($redis))->clear(123);

        self::assertNull($redis->valueFor('bot:interaction_state:123'));
    }
}
