<?php

namespace App\Currency\Infrastructure\Persistence\Redis;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateId;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Currency\Application\Cache\ExchangeRateCacheLookup;
use App\Currency\Application\Cache\ExchangeRateCacheLookupStatus;
use App\Currency\Domain\Entity\ExchangeRate;
use App\Currency\Domain\ValueObject\ExchangeRateMethod;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

final readonly class CurrentDateRateCachePayloadCodec
{
    private const int VERSION = 2;
    private const int MAX_PAYLOAD_LENGTH = 16_384;
    private const string DATE_FORMAT = 'Y-m-d';
    private const string DATE_TIME_FORMAT = 'Y-m-d\TH:i:s.uP';

    public function encode(
        ExchangeRateCacheLookup $lookup,
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
    ): string {
        if (!$lookup->isCacheable()) {
            throw new InvalidArgumentException('A non-cacheable exchange-rate lookup cannot be encoded.');
        }
        if (!$this->rateMatchesScope($lookup, $sourceCurrency, $targetCurrency, $requestedRateDate, $requestedProvider)) {
            throw new InvalidArgumentException('The exchange-rate cache result does not match its lookup scope.');
        }

        return json_encode([
            'version' => self::VERSION,
            'lookup_scope' => [
                'source_currency' => (string) $sourceCurrency,
                'target_currency' => (string) $targetCurrency,
                'requested_rate_date' => $requestedRateDate->format(self::DATE_FORMAT),
                'requested_provider' => $requestedProvider,
            ],
            'status' => $lookup->status->value,
            'complete_resolution' => $lookup->completeResolution,
            'provider_fallback_used' => $lookup->providerFallbackUsed,
            'previous_day_fallback_used' => $lookup->previousDayFallbackUsed,
            'rate' => $lookup->rate === null ? null : $this->encodeRate($lookup->rate),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public function decode(
        string $payload,
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
    ): ?ExchangeRateCacheLookup {
        if (strlen($payload) > self::MAX_PAYLOAD_LENGTH) {
            return null;
        }

        try {
            $data = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
            if (
                !is_array($data)
                || !$this->hasExactKeys($data, [
                    'version',
                    'lookup_scope',
                    'status',
                    'complete_resolution',
                    'provider_fallback_used',
                    'previous_day_fallback_used',
                    'rate',
                ])
                || $data['version'] !== self::VERSION
                || !is_string($data['status'])
                || !is_bool($data['complete_resolution'])
                || !is_bool($data['provider_fallback_used'])
                || !is_bool($data['previous_day_fallback_used'])
            ) {
                return null;
            }
            if (!$this->isExpectedScope(
                $data['lookup_scope'],
                $sourceCurrency,
                $targetCurrency,
                $requestedRateDate,
                $requestedProvider,
            )) {
                return null;
            }

            $status = ExchangeRateCacheLookupStatus::tryFrom($data['status']);
            if ($status === null || $status === ExchangeRateCacheLookupStatus::NOT_CACHED) {
                return null;
            }

            $rate = $data['rate'] === null ? null : $this->decodeRate($data['rate']);

            $lookup = $this->decodeLookup(
                $status,
                $rate,
                $data['complete_resolution'],
                $data['provider_fallback_used'],
                $data['previous_day_fallback_used'],
            );

            return $lookup !== null
                && $this->rateMatchesScope($lookup, $sourceCurrency, $targetCurrency, $requestedRateDate, $requestedProvider)
                    ? $lookup
                    : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, string|null>
     */
    private function encodeRate(ExchangeRate $rate): array
    {
        return [
            'id' => (string) $rate->getId(),
            'source_currency' => (string) $rate->getSourceCurrency(),
            'target_currency' => (string) $rate->getTargetCurrency(),
            'rate' => $rate->getRate()->value,
            'requested_rate_date' => $rate->getRequestedRateDate()->format(self::DATE_FORMAT),
            'rate_date' => $rate->getRateDate()->format(self::DATE_FORMAT),
            'published_at' => $rate->getPublishedAt()?->format(self::DATE_TIME_FORMAT),
            'requested_provider' => $rate->getRequestedProvider(),
            'provider' => $rate->getProvider(),
            'retrieved_at' => $rate->getRetrievedAt()->format(self::DATE_TIME_FORMAT),
            'method' => $rate->getMethod()?->value,
        ];
    }

    private function decodeRate(mixed $data): ExchangeRate
    {
        if (
            !is_array($data)
            || !$this->hasExactKeys($data, [
                'id',
                'source_currency',
                'target_currency',
                'rate',
                'requested_rate_date',
                'rate_date',
                'published_at',
                'requested_provider',
                'provider',
                'retrieved_at',
                'method',
            ])
            || !is_string($data['id'])
            || !is_string($data['source_currency'])
            || !is_string($data['target_currency'])
            || !is_string($data['rate'])
            || !is_string($data['requested_rate_date'])
            || !is_string($data['rate_date'])
            || ($data['published_at'] !== null && !is_string($data['published_at']))
            || ($data['requested_provider'] !== null && !is_string($data['requested_provider']))
            || !is_string($data['provider'])
            || !is_string($data['retrieved_at'])
            || ($data['method'] !== null && !is_string($data['method']))
        ) {
            throw new InvalidArgumentException('Invalid exchange-rate cache payload.');
        }

        $id = ExchangeRateId::fromString($data['id']);
        if ($id->toRfc4122() !== $data['id']) {
            throw new InvalidArgumentException('Invalid exchange-rate cache identifier.');
        }

        $sourceCurrency = CurrencyCode::fromString($data['source_currency']);
        if ((string) $sourceCurrency !== $data['source_currency']) {
            throw new InvalidArgumentException('Invalid source currency in exchange-rate cache payload.');
        }

        $targetCurrency = CurrencyCode::fromString($data['target_currency']);
        if ((string) $targetCurrency !== $data['target_currency']) {
            throw new InvalidArgumentException('Invalid target currency in exchange-rate cache payload.');
        }

        $method = $data['method'] === null ? null : ExchangeRateMethod::tryFrom($data['method']);
        if ($data['method'] !== null && $method === null) {
            throw new InvalidArgumentException('Invalid exchange-rate method in cache payload.');
        }

        return ExchangeRate::create(
            sourceCurrency: $sourceCurrency,
            targetCurrency: $targetCurrency,
            rate: ExchangeRateValue::fromString($data['rate']),
            requestedRateDate: $this->parseDate($data['requested_rate_date']),
            rateDate: $this->parseDate($data['rate_date']),
            publishedAt: $data['published_at'] === null ? null : $this->parseDateTime($data['published_at']),
            requestedProvider: $data['requested_provider'],
            provider: $data['provider'],
            retrievedAt: $this->parseDateTime($data['retrieved_at']),
            method: $method,
            id: $id,
        );
    }

    private function decodeLookup(
        ExchangeRateCacheLookupStatus $status,
        ?ExchangeRate $rate,
        bool $completeResolution,
        bool $providerFallbackUsed,
        bool $previousDayFallbackUsed,
    ): ?ExchangeRateCacheLookup {
        if ($status === ExchangeRateCacheLookupStatus::RATE_FOUND) {
            if ($rate === null || (!$completeResolution && ($providerFallbackUsed || $previousDayFallbackUsed))) {
                return null;
            }

            return $completeResolution
                ? ExchangeRateCacheLookup::completedRateFound($rate, $providerFallbackUsed, $previousDayFallbackUsed)
                : ExchangeRateCacheLookup::rateFound($rate);
        }

        if ($rate !== null || $providerFallbackUsed || $previousDayFallbackUsed) {
            return null;
        }

        return $completeResolution
            ? ExchangeRateCacheLookup::completedMiss()
            : ExchangeRateCacheLookup::confirmedMiss();
    }

    private function isExpectedScope(
        mixed $scope,
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
    ): bool {
        return is_array($scope)
            && $this->hasExactKeys($scope, [
                'source_currency',
                'target_currency',
                'requested_rate_date',
                'requested_provider',
            ])
            && $scope['source_currency'] === (string) $sourceCurrency
            && $scope['target_currency'] === (string) $targetCurrency
            && $scope['requested_rate_date'] === $requestedRateDate->format(self::DATE_FORMAT)
            && $scope['requested_provider'] === $requestedProvider;
    }

    private function rateMatchesScope(
        ExchangeRateCacheLookup $lookup,
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
    ): bool {
        if ($lookup->rate === null) {
            return true;
        }

        $rateRequestedProvider = $lookup->rate->getRequestedProvider();
        $providerMatches = $rateRequestedProvider === $requestedProvider
            || (
                $lookup->providerFallbackUsed
                && $requestedProvider !== null
                && $rateRequestedProvider === null
            );
        $requestedDate = $requestedRateDate->format(self::DATE_FORMAT);
        $rateDate = $lookup->rate->getRequestedRateDate()->format(self::DATE_FORMAT);
        $dateMatches = $rateDate === $requestedDate
            || (
                $lookup->previousDayFallbackUsed
                && $rateDate === $requestedRateDate->modify('-1 day')->format(self::DATE_FORMAT)
            );

        return $lookup->rate->getSourceCurrency()->equals($sourceCurrency)
            && $lookup->rate->getTargetCurrency()->equals($targetCurrency)
            && $dateMatches
            && $providerMatches;
    }

    private function parseDate(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!' . self::DATE_FORMAT, $value);
        if ($date === false || $date->format(self::DATE_FORMAT) !== $value) {
            throw new InvalidArgumentException('Invalid date in exchange-rate cache payload.');
        }

        return $date;
    }

    private function parseDateTime(string $value): DateTimeImmutable
    {
        $dateTime = DateTimeImmutable::createFromFormat('!' . self::DATE_TIME_FORMAT, $value);
        if ($dateTime === false || $dateTime->format(self::DATE_TIME_FORMAT) !== $value) {
            throw new InvalidArgumentException('Invalid date-time in exchange-rate cache payload.');
        }

        return $dateTime;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string> $expectedKeys
     */
    private function hasExactKeys(array $data, array $expectedKeys): bool
    {
        $keys = array_keys($data);
        sort($keys);
        sort($expectedKeys);

        return $keys === $expectedKeys;
    }
}
