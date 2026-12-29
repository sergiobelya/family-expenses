<?php

namespace App\Presentation\Telegram\Infrastructure\Persistence\Redis;

use App\Core\Application\Messenger\CommandFence;
use App\Core\Application\Messenger\CommandFenceRejectedException;
use App\Presentation\Telegram\Inbox\TelegramChatFencePublisherInterface;
use InvalidArgumentException;
use LogicException;
use Predis\ClientInterface;

final readonly class RedisTelegramChatFencePublisher implements TelegramChatFencePublisherInterface
{
    private const string PUBLISH_FENCE_SCRIPT = <<<'LUA'
-- telegram_chat_fence_publish
local token = tonumber(ARGV[1])
local ttl = tonumber(ARGV[2])
local version = tonumber(redis.call('HGET', KEYS[1], 'version')) or 0
local fence = tonumber(redis.call('HGET', KEYS[1], 'fence')) or 0
if token < fence then
    return {-1, version, fence}
end
if token > fence then
    fence = token
end
redis.call('HSET', KEYS[1], 'version', version, 'fence', fence)
redis.call('EXPIRE', KEYS[1], ttl)
return {1, version, fence}
LUA;

    public function __construct(
        private ClientInterface $redis,
        private TelegramInteractionStateRedisKeys $keys,
    ) {}

    #[\Override]
    public function publish(CommandFence $fence, int $ttlSeconds): int
    {
        if ($fence->resourceType !== CommandFence::TELEGRAM_PRIVATE_CHAT || $ttlSeconds < 1) {
            throw new InvalidArgumentException('Invalid Telegram chat fence publication request.');
        }

        $result = $this->redis->eval(
            self::PUBLISH_FENCE_SCRIPT,
            1,
            $this->keys->meta($fence->resourceId),
            (string) $fence->token,
            (string) $ttlSeconds,
        );
        if (!is_array($result) || !isset($result[0], $result[1], $result[2]) || (int) $result[0] !== 1) {
            throw CommandFenceRejectedException::stale();
        }
        if ((int) $result[2] !== $fence->token || (int) $result[1] < 0) {
            throw new LogicException('Redis returned an invalid Telegram chat fence publication result.');
        }

        return (int) $result[1];
    }
}
