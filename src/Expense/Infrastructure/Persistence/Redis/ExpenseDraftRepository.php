<?php

namespace App\Expense\Infrastructure\Persistence\Redis;

use App\Expense\Application\Draft\ExpenseDraft;
use App\Expense\Application\Draft\ExpenseDraftConcurrencyException;
use App\Expense\Application\Draft\ExpenseDraftRepositoryInterface;
use App\Core\Application\Messenger\CommandFenceContextInterface;
use App\Core\Application\Messenger\CommandFenceMetadataKeyInterface;
use App\Core\Application\Messenger\CommandFenceRejectedException;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftInteractionState;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftInteractionStateRepositoryInterface;
use Predis\ClientInterface;
use LogicException;

readonly class ExpenseDraftRepository implements ExpenseDraftRepositoryInterface, ExpenseDraftInteractionStateRepositoryInterface
{
    private const string PREFIX = 'expense:draft:';
    private const string FENCED_READ_SCRIPT = <<<'LUA'
-- expense_draft_fenced_read
local fence = tonumber(redis.call('HGET', KEYS[2], 'fence'))
local token = tonumber(ARGV[1])
if not fence or token < fence then
    return {-1}
end
return {1, redis.call('GET', KEYS[1]) or ''}
LUA;

    private const string COMPARE_AND_SET_SCRIPT = <<<'LUA'
local raw = redis.call('GET', KEYS[1])
local fence = tonumber(redis.call('HGET', KEYS[2], 'fence'))
local stateVersion = tonumber(redis.call('HGET', KEYS[2], 'version'))
local token = tonumber(ARGV[3])
if not fence or not stateVersion or token < fence then
    return -1
end
if stateVersion ~= tonumber(ARGV[4]) then
    return -2
end
local draftRevision = -1
local interactionRevision = -1
if raw then
    local ok, payload = pcall(cjson.decode, raw)
    if not ok then
        return 0
    end
    draftRevision = tonumber(payload['draft_revision']) or 0
    if payload['draft'] == nil then
        draftRevision = 0
    end
    if payload['interaction'] ~= nil and payload['interaction'] ~= cjson.null then
        interactionRevision = tonumber(payload['interaction_revision']) or 0
    elseif payload['draft'] == nil and payload['telegram_user_id'] ~= nil and payload['chat_id'] ~= nil then
        interactionRevision = 0
    end
end
if draftRevision ~= tonumber(ARGV[1]) or interactionRevision ~= tonumber(ARGV[2]) then
    return 0
end
if tonumber(ARGV[5]) > 0 then
    redis.call('SETEX', KEYS[1], ARGV[5], ARGV[6])
else
    redis.call('SET', KEYS[1], ARGV[6])
end
local nextVersion = stateVersion + 1
redis.call('HSET', KEYS[2], 'fence', token, 'version', nextVersion)
redis.call('EXPIRE', KEYS[2], tonumber(ARGV[7]))
return {1, nextVersion}
LUA;
    private const string DELETE_IF_REVISION_SCRIPT = <<<'LUA'
local fence = tonumber(redis.call('HGET', KEYS[2], 'fence'))
local stateVersion = tonumber(redis.call('HGET', KEYS[2], 'version'))
local token = tonumber(ARGV[2])
if not fence or not stateVersion or token < fence then
    return -1
end
if stateVersion ~= tonumber(ARGV[3]) then
    return -2
end
local raw = redis.call('GET', KEYS[1])
if not raw then
    local nextVersion = stateVersion + 1
    redis.call('HSET', KEYS[2], 'fence', token, 'version', nextVersion)
    redis.call('EXPIRE', KEYS[2], tonumber(ARGV[4]))
    return {1, nextVersion}
end
local ok, payload = pcall(cjson.decode, raw)
if not ok then
    return 0
end
local revision = tonumber(payload['draft_revision']) or 0
if payload['draft'] == nil then
    revision = 0
end
if tonumber(ARGV[1]) >= 0 and revision ~= tonumber(ARGV[1]) then
    return 0
end
redis.call('DEL', KEYS[1])
local nextVersion = stateVersion + 1
redis.call('HSET', KEYS[2], 'fence', token, 'version', nextVersion)
redis.call('EXPIRE', KEYS[2], tonumber(ARGV[4]))
return {1, nextVersion}
LUA;

    public function __construct(
        private ClientInterface $redis,
        private ExpenseDraftSerializer $serializer,
        private CommandFenceContextInterface $fenceContext,
        private CommandFenceMetadataKeyInterface $fenceMetadataKeys,
        private int $fenceMetaTtlSeconds,
    ) {
        if ($this->fenceMetaTtlSeconds < 1) {
            throw new LogicException('Expense draft fence metadata TTL must be positive.');
        }
    }

    #[\Override]
    public function find(UserId $userId, FamilyId $familyId): ?ExpenseDraft
    {
        $payload = $this->readPayload($userId, $familyId);
        if ($payload === null) {
            return null;
        }

        return $this->serializer->deserializeDraft($payload);
    }

    #[\Override]
    public function findInteractionState(UserId $userId, FamilyId $familyId): ?ExpenseDraftInteractionState
    {
        $payload = $this->readPayload($userId, $familyId);
        if ($payload === null) {
            return null;
        }

        return $this->serializer->deserializeInteractionState($payload);
    }

    #[\Override]
    public function save(ExpenseDraft $draft): void
    {
        $interaction = $this->findInteractionState($draft->userId, $draft->familyId);
        $this->write($draft, $interaction, true, false);
    }

    #[\Override]
    public function saveInteractionState(ExpenseDraft $draft, ExpenseDraftInteractionState $state): void
    {
        $userId = $draft->userId;
        $familyId = $draft->familyId;
        $storedDraft = $this->find($userId, $familyId);
        if ($storedDraft === null) {
            throw new LogicException('Cannot persist Telegram interaction state without an expense draft.');
        }
        $currentState = $this->findInteractionState($userId, $familyId);
        if ($draft->persistenceRevision !== $storedDraft->persistenceRevision) {
            throw new ExpenseDraftConcurrencyException();
        }
        if ($state->draftUpdatedAt !== null && !$state->isSynchronizedWithDraft($storedDraft->updatedAt)) {
            throw new ExpenseDraftConcurrencyException();
        }

        $interactionActivity = $currentState === null || $state->cardRevision !== $currentState->cardRevision;
        if ($interactionActivity) {
            $draft->refreshExpiry();
        }
        $state->synchronizeWithDraft($draft->updatedAt);
        $this->write($draft, $state, $interactionActivity, true);
    }

    private function write(
        ExpenseDraft $draft,
        ?ExpenseDraftInteractionState $interaction,
        bool $draftChanged,
        bool $interactionChanged,
    ): void {
        $key = $this->key($draft->userId, $draft->familyId);
        $draftRevision = $draft->persistenceRevision ?? -1;
        $interactionRevision = $interaction === null ? -1 : ($interaction->persistenceRevision ?? -1);
        $encoded = $this->encodePayload($draft, $interaction, $draftChanged, $interactionChanged);
        $fence = $this->fenceContext->currentFence();
        if ($fence === null) {
            throw CommandFenceRejectedException::stale();
        }
        $expectedStateVersion = $this->fenceContext->currentStateVersion();
        if (!$this->compareAndSet(
            $key,
            $this->fenceMetadataKeys->keyFor($fence),
            $fence->token,
            $expectedStateVersion,
            $draftRevision,
            $interactionRevision,
            $this->calculateTtl($draft),
            $encoded,
        )) {
            throw new ExpenseDraftConcurrencyException();
        }

        if ($draftChanged) {
            $draft->persistenceRevision = max(0, $draftRevision) + 1;
        }
        if ($interactionChanged && $interaction !== null) {
            $interaction->persistenceRevision = max(0, $interactionRevision) + 1;
        }
    }

    private function encodePayload(
        ExpenseDraft $draft,
        ?ExpenseDraftInteractionState $interaction,
        bool $draftChanged,
        bool $interactionChanged,
    ): string {
        $draftRevision = ($draft->persistenceRevision ?? 0) + (int) $draftChanged;
        $interactionRevision = $interaction === null
            ? null
            : ($interaction->persistenceRevision ?? 0) + (int) $interactionChanged;

        return json_encode($this->serializer->serialize(
            $draft,
            $interaction,
            $draftRevision,
            $interactionRevision,
        ), JSON_THROW_ON_ERROR);
    }

    private function compareAndSet(
        string $key,
        string $fenceKey,
        int $fenceToken,
        int $expectedStateVersion,
        int $draftRevision,
        int $interactionRevision,
        int $ttl,
        string $payload,
    ): bool {
        $result = $this->redis->eval(
            self::COMPARE_AND_SET_SCRIPT,
            2,
            $key,
            $fenceKey,
            (string) $draftRevision,
            (string) $interactionRevision,
            (string) $fenceToken,
            (string) $expectedStateVersion,
            (string) $ttl,
            $payload,
            (string) $this->fenceMetaTtlSeconds,
        );
        if (is_array($result) && in_array((int) ($result[0] ?? 0), [-1, -2], true)) {
            throw CommandFenceRejectedException::stale();
        }
        if (!is_array($result) || !isset($result[0], $result[1]) || (int) $result[0] !== 1) {
            return false;
        }

        $this->fenceContext->advanceStateVersion($expectedStateVersion, (int) $result[1]);

        return true;
    }

    #[\Override]
    public function remove(UserId $userId, FamilyId $familyId, ?int $expectedRevision = null): void
    {
        $key = $this->key($userId, $familyId);
        $fence = $this->fenceContext->currentFence();
        if ($fence === null) {
            throw CommandFenceRejectedException::stale();
        }
        $expectedStateVersion = $this->fenceContext->currentStateVersion();

        $result = $this->redis->eval(
            self::DELETE_IF_REVISION_SCRIPT,
            2,
            $key,
            $this->fenceMetadataKeys->keyFor($fence),
            (string) ($expectedRevision ?? -1),
            (string) $fence->token,
            (string) $expectedStateVersion,
            (string) $this->fenceMetaTtlSeconds,
        );
        if (is_array($result) && in_array((int) ($result[0] ?? 0), [-1, -2], true)) {
            throw CommandFenceRejectedException::stale();
        }
        if (!is_array($result) || !isset($result[0], $result[1]) || (int) $result[0] !== 1) {
            throw new ExpenseDraftConcurrencyException();
        }
        $this->fenceContext->advanceStateVersion($expectedStateVersion, (int) $result[1]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readPayload(UserId $userId, FamilyId $familyId): ?array
    {
        $fence = $this->fenceContext->currentFence();
        if ($fence === null) {
            throw CommandFenceRejectedException::stale();
        }

        $result = $this->redis->eval(
            self::FENCED_READ_SCRIPT,
            2,
            $this->key($userId, $familyId),
            $this->fenceMetadataKeys->keyFor($fence),
            (string) $fence->token,
        );
        if (!is_array($result) || !isset($result[0]) || (int) $result[0] !== 1) {
            throw CommandFenceRejectedException::stale();
        }
        $raw = $result[1] ?? '';
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function key(UserId $userId, FamilyId $familyId): string
    {
        return self::PREFIX . $userId->toRfc4122() . ':' . $familyId->toRfc4122();
    }

    private function calculateTtl(ExpenseDraft $draft): int
    {
        if ($draft->status->isTerminal()) {
            // Terminal drafts are kept briefly for recovery, then removed
            return 3600; // 1 hour
        }

        if ($draft->status->isDurable()) {
            // Saving/SaveUnknown data must remain available until reconciliation.
            return 0;
        }

        // Active/Paused — preserve the remaining lifetime, never extend it on persistence alone.
        $remaining = (int) ($draft->expiresAt->getTimestamp() - time());
        return max(1, $remaining);
    }
}
