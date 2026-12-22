<?php

namespace App\Presentation\Telegram\Infrastructure\Persistence\Redis;

use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\Interaction\UserInteractionStateRepositoryInterface;
use Predis\ClientInterface;

final readonly class RedisUserInteractionStateRepository implements UserInteractionStateRepositoryInterface
{
    private const string PREFIX = 'bot:interaction_state:';
    private const int TTL_SECONDS = 86400;

    public function __construct(private ClientInterface $redis) {}

    #[\Override]
    public function get(int $telegramUserId): ?UserInteractionState
    {
        $raw = $this->redis->get(self::PREFIX . $telegramUserId);
        if (!$raw) {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }

        return UserInteractionState::fromArray($decoded);
    }

    #[\Override]
    public function set(UserInteractionState $state, ?int $ttl = null): void
    {
        $key = self::PREFIX . $state->telegramUserId;
        $encoded = json_encode($state->toArray(), JSON_THROW_ON_ERROR);
        $this->redis->setex($key, $ttl ?? self::TTL_SECONDS, $encoded);
    }

    #[\Override]
    public function clear(int $telegramUserId): void
    {
        $this->redis->del(self::PREFIX . $telegramUserId);
    }
}
