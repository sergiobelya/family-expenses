<?php

namespace App\Expense\Infrastructure\Persistence\Redis;

use App\Expense\Application\Draft\ExpenseDraft;
use App\Expense\Application\Draft\ExpenseDraftConcurrencyException;
use App\Expense\Application\Draft\ExpenseDraftRepositoryInterface;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftInteractionState;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftInteractionStateRepositoryInterface;
use Predis\ClientInterface;
use LogicException;

readonly class ExpenseDraftRepository implements ExpenseDraftRepositoryInterface, ExpenseDraftInteractionStateRepositoryInterface
{
    private const string PREFIX = 'expense:draft:';
    private const string COMPARE_AND_SET_SCRIPT = <<<'LUA'
local raw = redis.call('GET', KEYS[1])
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
if tonumber(ARGV[3]) > 0 then
    redis.call('SETEX', KEYS[1], ARGV[3], ARGV[4])
else
    redis.call('SET', KEYS[1], ARGV[4])
end
return 1
LUA;
    private const string DELETE_IF_REVISION_SCRIPT = <<<'LUA'
local raw = redis.call('GET', KEYS[1])
if not raw then
    return 1
end
local ok, payload = pcall(cjson.decode, raw)
if not ok then
    return 0
end
local revision = tonumber(payload['draft_revision']) or 0
if payload['draft'] == nil then
    revision = 0
end
if revision ~= tonumber(ARGV[1]) then
    return 0
end
redis.call('DEL', KEYS[1])
return 1
LUA;

    public function __construct(
        private ClientInterface $redis,
        private ExpenseDraftSerializer $serializer,
    ) {}

    #[\Override]
    public function find(UserId $userId, FamilyId $familyId): ?ExpenseDraft
    {
        $key = self::PREFIX . $userId->toRfc4122() . ':' . $familyId->toRfc4122();
        $raw = $this->redis->get($key);
        if (!$raw) {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }

        return $this->serializer->deserializeDraft($decoded);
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
        if (!$this->compareAndSet($key, $draftRevision, $interactionRevision, $this->calculateTtl($draft), $encoded)) {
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

    private function compareAndSet(string $key, int $draftRevision, int $interactionRevision, int $ttl, string $payload): bool
    {
        $result = $this->redis->eval(
            self::COMPARE_AND_SET_SCRIPT,
            1,
            $key,
            (string) $draftRevision,
            (string) $interactionRevision,
            (string) $ttl,
            $payload,
        );

        return (int) $result === 1;
    }

    #[\Override]
    public function remove(UserId $userId, FamilyId $familyId, ?int $expectedRevision = null): void
    {
        $key = $this->key($userId, $familyId);
        if ($expectedRevision === null) {
            $this->redis->del($key);
            return;
        }

        $result = $this->redis->eval(self::DELETE_IF_REVISION_SCRIPT, 1, $key, (string) $expectedRevision);
        if ((int) $result !== 1) {
            throw new ExpenseDraftConcurrencyException();
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readPayload(UserId $userId, FamilyId $familyId): ?array
    {
        $raw = $this->redis->get($this->key($userId, $familyId));
        if (!$raw) {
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
