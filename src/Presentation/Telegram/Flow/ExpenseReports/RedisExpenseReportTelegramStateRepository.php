<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Core\Application\Messenger\CommandFence;
use App\Core\Application\Messenger\CommandFenceRejectedException;
use App\Presentation\Telegram\Infrastructure\Persistence\Redis\TelegramInteractionStateRedisKeys;
use App\Presentation\Telegram\Interaction\TelegramChatFenceContextInterface;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use InvalidArgumentException;
use LogicException;
use Predis\ClientInterface;
use Throwable;

final readonly class RedisExpenseReportTelegramStateRepository
{
    private const int TTL_SECONDS = 86400;

    private const string WRITE_SCRIPT = <<<'LUA'
-- telegram_report_pointer_write
local fence = tonumber(redis.call('HGET', KEYS[2], 'fence'))
local version = tonumber(redis.call('HGET', KEYS[2], 'version'))
local token = tonumber(ARGV[1])
if not fence or not version or token < fence then
    return {-1}
end
if version ~= tonumber(ARGV[2]) then
    return {0, version}
end
if token > fence then
    fence = token
end
local nextVersion = version + 1
redis.call('SET', KEYS[1], ARGV[3], 'EX', tonumber(ARGV[4]))
redis.call('HSET', KEYS[2], 'version', nextVersion, 'fence', fence)
redis.call('EXPIRE', KEYS[2], tonumber(ARGV[5]))
return {1, nextVersion}
LUA;

    private const string DELETE_SCRIPT = <<<'LUA'
-- telegram_report_pointer_delete
local fence = tonumber(redis.call('HGET', KEYS[2], 'fence'))
local version = tonumber(redis.call('HGET', KEYS[2], 'version'))
local token = tonumber(ARGV[1])
if not fence or not version or token < fence then
    return {-1}
end
if version ~= tonumber(ARGV[2]) then
    return {0, version}
end
if token > fence then
    fence = token
end
local nextVersion = version + 1
redis.call('DEL', KEYS[1])
redis.call('HSET', KEYS[2], 'version', nextVersion, 'fence', fence)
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

    public function save(ExpenseReportTelegramState $state): void
    {
        $fence = $this->fenceContext->currentFence();
        if (
            $fence === null
            || $fence->resourceType !== CommandFence::TELEGRAM_PRIVATE_CHAT
            || $fence->resourceId !== $state->chatId
            || $this->fenceContext->telegramUserId() !== $state->telegramUserId
        ) {
            throw new LogicException('Report delivery state writes require the matching Telegram chat fence.');
        }
        $expectedVersion = $this->fenceContext->currentStateVersion();

        $payload = json_encode([
            'report_id' => (string) $state->reportId,
            'family_id' => (string) $state->familyId,
            'user_id' => (string) $state->userId,
            'telegram_user_id' => $state->telegramUserId,
            'chat_id' => $state->chatId,
            'language' => $state->language,
            'family_name' => $state->familyName,
            'progress_message_id' => $state->progressMessageId,
            'revision' => $state->revision,
        ], JSON_THROW_ON_ERROR);
        $result = $this->redis->eval(
            self::WRITE_SCRIPT,
            2,
            $this->key($state),
            $this->keys->meta($fence->resourceId),
            (string) $fence->token,
            (string) $expectedVersion,
            $payload,
            (string) self::TTL_SECONDS,
            (string) $this->fenceMetaTtlSeconds,
        );
        if (!is_array($result) || !isset($result[0], $result[1]) || (int) $result[0] !== 1) {
            throw CommandFenceRejectedException::stale();
        }
        $this->fenceContext->advanceStateVersion($expectedVersion, (int) $result[1]);
    }

    public function find(string $reportId, string $userId): ?ExpenseReportTelegramState
    {
        $payloadJson = $this->redis->get($this->keyFor($reportId, $userId));
        if (!is_string($payloadJson)) {
            return null;
        }
        $payload = json_decode($payloadJson, true);
        if (!is_array($payload)) {
            return null;
        }

        $fields = [
            'report_id', 'family_id', 'user_id', 'telegram_user_id', 'chat_id', 'language',
            'family_name', 'progress_message_id', 'revision',
        ];
        foreach ($fields as $field) {
            if (!array_key_exists($field, $payload)) {
                return null;
            }
        }
        $reportId = $payload['report_id'] ?? null;
        $familyId = $payload['family_id'] ?? null;
        $userId = $payload['user_id'] ?? null;
        $telegramUserId = $payload['telegram_user_id'] ?? null;
        $chatId = $payload['chat_id'] ?? null;
        $language = $payload['language'] ?? null;
        $familyName = $payload['family_name'] ?? null;
        $progressMessageId = $payload['progress_message_id'] ?? null;
        $revision = $payload['revision'] ?? null;
        if (
            !is_string($reportId)
            || !is_string($familyId)
            || !is_string($userId)
            || !is_int($telegramUserId)
            || !is_int($chatId)
            || !is_string($language)
            || !is_string($familyName)
            || ($progressMessageId !== null && !is_int($progressMessageId))
            || !is_int($revision)
        ) {
            return null;
        }

        try {
            return new ExpenseReportTelegramState(
                ExpenseReportId::fromString($reportId),
                FamilyId::fromString($familyId),
                UserId::fromString($userId),
                $telegramUserId,
                $chatId,
                $language,
                $familyName,
                $progressMessageId,
                $revision,
            );
        } catch (Throwable) {
            return null;
        }
    }

    public function delete(string $reportId, string $userId): void
    {
        $fence = $this->fenceContext->currentFence();
        if ($fence === null || $fence->resourceType !== CommandFence::TELEGRAM_PRIVATE_CHAT) {
            throw new LogicException('Report delivery state deletion requires an active Telegram chat fence.');
        }
        $telegramUserId = $this->fenceContext->telegramUserId();
        $expectedVersion = $this->fenceContext->currentStateVersion();

        $result = $this->redis->eval(
            self::DELETE_SCRIPT,
            2,
            $this->keyFor($reportId, $userId),
            $this->keys->meta($fence->resourceId),
            (string) $fence->token,
            (string) $expectedVersion,
            (string) $this->fenceMetaTtlSeconds,
        );
        if (!is_array($result) || !isset($result[0], $result[1]) || (int) $result[0] !== 1) {
            throw CommandFenceRejectedException::stale();
        }
        $this->fenceContext->advanceStateVersion($expectedVersion, (int) $result[1]);
    }

    private function key(ExpenseReportTelegramState $state): string
    {
        return $this->keys->expenseReport((string) $state->userId, (string) $state->reportId);
    }

    private function keyFor(string $reportId, string $userId): string
    {
        return $this->keys->expenseReport($userId, $reportId);
    }
}
