<?php

namespace App\Tests\Unit\Currency\Application\RateResolution;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Application\Cache\CurrentDateRateCacheInterface;
use App\Currency\Application\Cache\ExchangeRateCacheLookup;
use DateInterval;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;

final class InMemoryCurrentDateRateCache implements CurrentDateRateCacheInterface
{
    /** @var array<string, array{lookup: ExchangeRateCacheLookup, versionAt: DateTimeImmutable, observedAt: DateTimeImmutable, expiresAt: DateTimeImmutable}> */
    private array $entries = [];

    public function __construct(private ?ClockInterface $clock = null) {}

    #[\Override]
    public function findByLookup(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
    ): ?ExchangeRateCacheLookup {
        $key = $this->key($sourceCurrency, $targetCurrency, $requestedRateDate, $requestedProvider);
        $entry = $this->entries[$key] ?? null;
        if ($entry === null) {
            return null;
        }
        if ($this->clock !== null && $entry['expiresAt'] <= $this->clock->now()) {
            unset($this->entries[$key]);

            return null;
        }

        return $entry['lookup'];
    }

    #[\Override]
    public function save(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
        ExchangeRateCacheLookup $lookup,
        DateTimeImmutable $versionAt,
        DateTimeImmutable $observedAt,
        int $ttlSeconds,
    ): void {
        $key = $this->key($sourceCurrency, $targetCurrency, $requestedRateDate, $requestedProvider);
        $existing = $this->entries[$key] ?? null;
        if ($existing !== null && $this->clock !== null && $existing['expiresAt'] <= $this->clock->now()) {
            unset($this->entries[$key]);
            $existing = null;
        }
        if ($existing !== null) {
            if ($existing['versionAt'] > $versionAt) {
                return;
            }
            if (
                $existing['versionAt'] == $versionAt
                && (int) $existing['lookup']->completeResolution >= (int) $lookup->completeResolution
            ) {
                return;
            }
        }

        $this->entries[$key] = [
            'lookup' => $lookup,
            'versionAt' => $versionAt,
            'observedAt' => $observedAt,
            'expiresAt' => $observedAt->add(new DateInterval('PT' . $ttlSeconds . 'S')),
        ];
    }

    private function key(CurrencyCode $source, CurrencyCode $target, DateTimeImmutable $date, ?string $provider): string
    {
        return serialize([$source, $target, $date->format('Y-m-d'), $provider]);
    }
}
