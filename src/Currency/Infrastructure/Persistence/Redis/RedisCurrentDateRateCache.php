<?php

namespace App\Currency\Infrastructure\Persistence\Redis;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Application\Cache\CurrentDateRateCacheInterface;
use App\Currency\Application\Cache\ExchangeRateCacheLookup;
use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;
use Predis\ClientInterface;

final readonly class RedisCurrentDateRateCache implements CurrentDateRateCacheInterface
{
    private const SAVE_IF_NEWER_SCRIPT = <<<'LUA'
local existingObservedAt = redis.call('HGET', KEYS[1], 'observed_at')
if existingObservedAt and tonumber(existingObservedAt) > tonumber(ARGV[1]) then
    return 0
end
redis.call('HSET', KEYS[1], 'observed_at', ARGV[1], 'lookup', ARGV[2])
redis.call('PEXPIREAT', KEYS[1], ARGV[3])
return 1
LUA;

    public function __construct(private ClientInterface $redis) {}

    #[\Override]
    public function findByLookup(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
    ): ?ExchangeRateCacheLookup {
        $key = $this->key($sourceCurrency, $targetCurrency, $requestedRateDate, $requestedProvider);
        $payload = $this->redis->hget($key, 'lookup');
        if (!is_string($payload)) {
            return null;
        }

        $serialized = base64_decode($payload, true);
        $value = $serialized === false ? null : unserialize($serialized, ['allowed_classes' => true]);
        if (!$value instanceof ExchangeRateCacheLookup || !$value->isCacheable()) {
            $this->redis->del($key);

            return null;
        }

        return $value;
    }

    #[\Override]
    public function save(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
        ExchangeRateCacheLookup $lookup,
        DateTimeImmutable $observedAt,
        int $ttlSeconds,
    ): void {
        if (!$lookup->isCacheable() || $ttlSeconds < 1) {
            throw new InvalidArgumentException('A cached rate lookup requires a cacheable result and positive TTL.');
        }

        $expiresAt = $observedAt->add(new DateInterval('PT' . $ttlSeconds . 'S'));
        $result = $this->redis->eval(
            self::SAVE_IF_NEWER_SCRIPT,
            1,
            $this->key($sourceCurrency, $targetCurrency, $requestedRateDate, $requestedProvider),
            $observedAt->format('Uu'),
            base64_encode(serialize($lookup)),
            (string) ($expiresAt->getTimestamp() * 1000 + (int) substr($expiresAt->format('u'), 0, 3)),
        );
        if (!in_array($result, [0, 1, '0', '1'], true)) {
            throw new RuntimeException('Failed to save the current-date exchange-rate cache entry.');
        }
    }

    private function key(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
    ): string {
        $lookupKey = serialize([
            $requestedProvider,
            (string) $sourceCurrency,
            (string) $targetCurrency,
            $requestedRateDate->format('Y-m-d'),
        ]);

        return 'family-expenses:currency:current-rate:' . hash('sha256', $lookupKey);
    }
}
