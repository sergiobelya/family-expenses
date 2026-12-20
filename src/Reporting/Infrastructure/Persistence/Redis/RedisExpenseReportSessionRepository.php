<?php

namespace App\Reporting\Infrastructure\Persistence\Redis;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Session\ExpenseReportSession;
use App\Reporting\Application\Session\ExpenseReportSessionRepositoryInterface;
use App\Reporting\Application\Session\ExpenseReportSessionSerializer;
use DateTimeImmutable;
use Predis\ClientInterface;
use Psr\Clock\ClockInterface;

final readonly class RedisExpenseReportSessionRepository implements ExpenseReportSessionRepositoryInterface
{
    private const string COMPARE_AND_SET_SCRIPT = <<<'LUA'
local raw = redis.call('GET', KEYS[1])
if not raw then
    return 0
end
local ok, payload = pcall(cjson.decode, raw)
if not ok then
    return 0
end
if tonumber(payload['revision']) ~= tonumber(ARGV[1]) then
    return 0
end
local generationKey = payload['generation_key']
if generationKey == cjson.null then
    generationKey = ''
end
if (generationKey or '') ~= ARGV[2] then
    return 0
end
local ttl = tonumber(ARGV[3])
if not ttl or ttl <= 0 then
    redis.call('DEL', KEYS[1])
    return 0
end
redis.call('SETEX', KEYS[1], ttl, ARGV[4])
return 1
LUA;

    public function __construct(
        private ClientInterface $redis,
        private ExpenseReportSessionSerializer $serializer,
        private ClockInterface $clock,
    ) {}

    #[\Override]
    public function create(ExpenseReportSession $session): void
    {
        $ttl = $this->remainingTtl($session->expiresAt);
        if ($ttl <= 0) {
            return;
        }
        $this->redis->setex($this->key($session), $ttl, $this->serializer->encode($session));
    }

    #[\Override]
    public function find(string $sessionId, FamilyId $familyId, UserId $userId, int $privateChatId): ?ExpenseReportSession
    {
        $key = $this->keyForScope($sessionId, $familyId, $userId, $privateChatId);
        $raw = $this->redis->get($key);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        try {
            $session = $this->serializer->decode($raw);
        } catch (\Throwable) {
            $this->redis->del($key);

            return null;
        }

        if ($session->expiresAt <= $this->clock->now()) {
            $this->redis->del($key);

            return null;
        }
        if (
            $session->id !== $sessionId
            || !$session->familyId->equals($familyId)
            || !$session->requestedByUserId->equals($userId)
            || $session->privateChatId !== $privateChatId
        ) {
            $this->redis->del($key);

            return null;
        }

        return $session;
    }

    #[\Override]
    public function save(
        ExpenseReportSession $session,
        int $expectedRevision,
        ?string $expectedGenerationKey,
    ): bool {
        $result = $this->redis->eval(
            self::COMPARE_AND_SET_SCRIPT,
            1,
            $this->key($session),
            (string) $expectedRevision,
            $expectedGenerationKey ?? '',
            (string) $this->remainingTtl($session->expiresAt),
            $this->serializer->encode($session),
        );

        return (int) $result === 1;
    }

    private function key(ExpenseReportSession $session): string
    {
        return $this->keyForScope(
            $session->id,
            $session->familyId,
            $session->requestedByUserId,
            $session->privateChatId,
        );
    }

    private function keyForScope(string $sessionId, FamilyId $familyId, UserId $userId, int $privateChatId): string
    {
        return implode(':', [
            'report:session',
            (string) $familyId,
            (string) $userId,
            (string) $privateChatId,
            $sessionId,
        ]);
    }

    private function remainingTtl(DateTimeImmutable $expiresAt): int
    {
        return max(0, $expiresAt->getTimestamp() - $this->clock->now()->getTimestamp());
    }
}
