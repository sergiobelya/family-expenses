<?php

namespace App\Presentation\Telegram\Infrastructure\Persistence\Redis;

use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\Interaction\UserInteractionStateRepositoryInterface;
use App\Presentation\Telegram\Interaction\TelegramChatFenceContextInterface;
use App\Core\Application\Messenger\CommandFence;
use App\Core\Application\Messenger\CommandFenceRejectedException;
use InvalidArgumentException;
use LogicException;
use Predis\ClientInterface;

final readonly class RedisUserInteractionStateRepository implements UserInteractionStateRepositoryInterface
{
    private const int TTL_SECONDS = 86400;

    private const string READ_SCRIPT = <<<'LUA'
-- telegram_interaction_state_read
local version = redis.call('HGET', KEYS[2], 'version')
local fence = redis.call('HGET', KEYS[2], 'fence')
if not version or not fence or tonumber(ARGV[1]) < tonumber(fence) then
    return {-1}
end
return {1, version, redis.call('GET', KEYS[1]) or ''}
LUA;

    private const string WRITE_SCRIPT = <<<'LUA'
-- telegram_interaction_state_write
local version = redis.call('HGET', KEYS[2], 'version')
local fence = redis.call('HGET', KEYS[2], 'fence')
local token = tonumber(ARGV[1])
if not version or not fence or token < tonumber(fence) then
    return {-1}
end
if tonumber(version) ~= tonumber(ARGV[2]) then
    return {0, version}
end
local nextVersion = tonumber(version) + 1
redis.call('SET', KEYS[1], ARGV[4], 'EX', tonumber(ARGV[3]))
redis.call('HSET', KEYS[2], 'version', nextVersion, 'fence', token)
redis.call('EXPIRE', KEYS[2], tonumber(ARGV[5]))
return {1, nextVersion}
LUA;

    private const string CLEAR_SCRIPT = <<<'LUA'
-- telegram_interaction_state_clear
local version = redis.call('HGET', KEYS[2], 'version')
local fence = redis.call('HGET', KEYS[2], 'fence')
local token = tonumber(ARGV[1])
if not version or not fence or token < tonumber(fence) then
    return {-1}
end
if tonumber(version) ~= tonumber(ARGV[2]) then
    return {0, version}
end
local nextVersion = tonumber(version) + 1
redis.call('DEL', KEYS[1])
redis.call('HSET', KEYS[2], 'version', nextVersion, 'fence', token)
redis.call('EXPIRE', KEYS[2], tonumber(ARGV[3]))
return {1, nextVersion}
LUA;

    public function __construct(
        private ClientInterface $redis,
        private TelegramInteractionStateRedisKeys $keys,
        private TelegramChatFenceContextInterface $fenceContext,
        private int $fenceMetaTtlSeconds,
    ) {
        if ($this->fenceMetaTtlSeconds < 1) {
            throw new InvalidArgumentException('Telegram interaction-state fence TTL must be positive.');
        }
    }

    #[\Override]
    public function get(int $telegramUserId): ?UserInteractionState
    {
        $fence = $this->fenceForUser($telegramUserId);
        $result = $this->redis->eval(
            self::READ_SCRIPT,
            2,
            $this->keys->state($telegramUserId),
            $this->keys->meta($fence->resourceId),
            (string) $fence->token,
        );
        if (!is_array($result) || !isset($result[0]) || (int) $result[0] !== 1 || !isset($result[1])) {
            throw CommandFenceRejectedException::stale();
        }

        $this->fenceContext->observeStateVersion((int) $result[1]);
        $raw = $result[2] ?? '';
        if (!is_string($raw) || $raw === '') {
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
        $fence = $this->fenceForUser($state->telegramUserId);
        $expectedVersion = $this->fenceContext->currentStateVersion();
        $stateTtl = $ttl ?? self::TTL_SECONDS;
        if ($stateTtl < 1) {
            throw new InvalidArgumentException('Telegram interaction-state TTL must be positive.');
        }
        $encoded = json_encode($state->toArray(), JSON_THROW_ON_ERROR);
        $result = $this->redis->eval(
            self::WRITE_SCRIPT,
            2,
            $this->keys->state($state->telegramUserId),
            $this->keys->meta($fence->resourceId),
            (string) $fence->token,
            (string) $expectedVersion,
            (string) $stateTtl,
            $encoded,
            (string) $this->fenceMetaTtlSeconds,
        );
        $this->advanceVersion($result, $expectedVersion);
    }

    #[\Override]
    public function clear(int $telegramUserId): void
    {
        $fence = $this->fenceForUser($telegramUserId);
        $expectedVersion = $this->fenceContext->currentStateVersion();
        $result = $this->redis->eval(
            self::CLEAR_SCRIPT,
            2,
            $this->keys->state($telegramUserId),
            $this->keys->meta($fence->resourceId),
            (string) $fence->token,
            (string) $expectedVersion,
            (string) $this->fenceMetaTtlSeconds,
        );
        $this->advanceVersion($result, $expectedVersion);
    }

    private function fenceForUser(int $telegramUserId): CommandFence
    {
        $fence = $this->fenceContext->currentFence();
        if (
            $fence === null
            || $fence->resourceType !== CommandFence::TELEGRAM_PRIVATE_CHAT
            || $this->fenceContext->telegramUserId() !== $telegramUserId
        ) {
            throw new LogicException('Telegram interaction state access requires its active private-chat fence.');
        }

        return $fence;
    }

    private function advanceVersion(mixed $result, int $expectedVersion): void
    {
        if (!is_array($result) || !isset($result[0], $result[1]) || (int) $result[0] !== 1) {
            throw CommandFenceRejectedException::stale();
        }

        $this->fenceContext->advanceStateVersion($expectedVersion, (int) $result[1]);
    }
}
