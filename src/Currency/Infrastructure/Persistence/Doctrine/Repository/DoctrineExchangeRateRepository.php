<?php

namespace App\Currency\Infrastructure\Persistence\Doctrine\Repository;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Domain\Entity\ExchangeRate;
use App\Currency\Domain\ValueObject\ExchangeRateId;
use App\Currency\Domain\ValueObject\ExchangeRateMethod;
use App\Currency\Domain\ValueObject\ExchangeRateValue;
use App\Currency\Domain\Repository\ExchangeRateRepositoryInterface;
use App\Currency\Infrastructure\Persistence\Doctrine\ExchangeRateLookupLock;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use LogicException;

final readonly class DoctrineExchangeRateRepository implements ExchangeRateRepositoryInterface
{
    public function __construct(
        private Connection $connection,
        private ExchangeRateLookupLock $lookupLock,
    ) {}

    #[\Override]
    public function findByLookup(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
    ): ?ExchangeRate {
        $row = $this->connection->fetchAssociative(
            'SELECT id, source_currency, target_currency, rate, requested_rate_date, rate_date, published_at, '
            . 'requested_provider, provider, retrieved_at, method FROM exchange_rates '
            . 'WHERE requested_provider IS NOT DISTINCT FROM :requested_provider '
            . 'AND source_currency = :source_currency AND target_currency = :target_currency '
            . 'AND requested_rate_date = :requested_rate_date',
            $this->lookupParameters($sourceCurrency, $targetCurrency, $requestedRateDate, $requestedProvider),
        );

        return $row === false ? null : $this->mapRow($row);
    }

    #[\Override]
    public function save(ExchangeRate $exchangeRate): ExchangeRate
    {
        return $this->connection->transactional(fn(): ExchangeRate => $this->persist($exchangeRate));
    }

    private function persist(ExchangeRate $exchangeRate): ExchangeRate
    {
        $this->lookupLock->acquire(
            $exchangeRate->getRequestedProvider(),
            $exchangeRate->getSourceCurrency(),
            $exchangeRate->getTargetCurrency(),
            $exchangeRate->getRequestedRateDate(),
        );
        $id = $this->upsert($exchangeRate);
        $this->removeMatchingMiss($exchangeRate);
        if ($id === null) {
            $persistedRate = $this->findByLookup(
                $exchangeRate->getSourceCurrency(),
                $exchangeRate->getTargetCurrency(),
                $exchangeRate->getRequestedRateDate(),
                $exchangeRate->getRequestedProvider(),
            );
            if ($persistedRate === null) {
                throw new LogicException('Failed to persist an exchange rate.');
            }

            return $persistedRate;
        }

        return ExchangeRate::create(
            sourceCurrency: $exchangeRate->getSourceCurrency(),
            targetCurrency: $exchangeRate->getTargetCurrency(),
            rate: $exchangeRate->getRate(),
            requestedRateDate: $exchangeRate->getRequestedRateDate(),
            rateDate: $exchangeRate->getRateDate(),
            publishedAt: $exchangeRate->getPublishedAt(),
            requestedProvider: $exchangeRate->getRequestedProvider(),
            provider: $exchangeRate->getProvider(),
            retrievedAt: $exchangeRate->getRetrievedAt(),
            method: $exchangeRate->getMethod(),
            id: ExchangeRateId::fromString($id),
        );
    }

    private function upsert(ExchangeRate $exchangeRate): ?string
    {
        $row = $this->connection->fetchAssociative(
            $this->upsertSql($exchangeRate),
            $this->rateParameters($exchangeRate),
        );
        if ($row === false) {
            return null;
        }
        if (!is_string($row['id'] ?? null)) {
            throw new LogicException('Failed to persist an exchange rate.');
        }

        return $row['id'];
    }

    private function upsertSql(ExchangeRate $exchangeRate): string
    {
        $index = $exchangeRate->getRequestedProvider() === null
            ? '(source_currency, target_currency, requested_rate_date) WHERE requested_provider IS NULL'
            : '(requested_provider, source_currency, target_currency, requested_rate_date) WHERE requested_provider IS NOT NULL';

        return 'INSERT INTO exchange_rates '
            . '(id, source_currency, target_currency, rate, requested_rate_date, rate_date, published_at, '
            . 'requested_provider, provider, retrieved_at, method) '
            . 'VALUES (:id, :source_currency, :target_currency, CAST(:rate AS NUMERIC), :requested_rate_date, '
            . ':rate_date, :published_at, :requested_provider, :provider, :retrieved_at, :method) '
            . 'ON CONFLICT ' . $index . ' DO UPDATE SET '
            . 'rate = EXCLUDED.rate, rate_date = EXCLUDED.rate_date, published_at = EXCLUDED.published_at, '
            . 'provider = EXCLUDED.provider, retrieved_at = EXCLUDED.retrieved_at, method = EXCLUDED.method '
            . 'WHERE exchange_rates.retrieved_at <= EXCLUDED.retrieved_at '
            . 'RETURNING id';
    }

    /** @return array<string, string|null> */
    private function rateParameters(ExchangeRate $exchangeRate): array
    {
        return [
            'id' => (string) $exchangeRate->getId(),
            'source_currency' => (string) $exchangeRate->getSourceCurrency(),
            'target_currency' => (string) $exchangeRate->getTargetCurrency(),
            'rate' => (string) $exchangeRate->getRate(),
            'requested_rate_date' => $this->formatDate($exchangeRate->getRequestedRateDate()),
            'rate_date' => $this->formatDate($exchangeRate->getRateDate()),
            'published_at' => $this->formatNullableDateTime($exchangeRate->getPublishedAt()),
            'requested_provider' => $exchangeRate->getRequestedProvider(),
            'provider' => $exchangeRate->getProvider(),
            'retrieved_at' => $this->formatDateTime($exchangeRate->getRetrievedAt()),
            'method' => $exchangeRate->getMethod()?->value,
        ];
    }

    private function removeMatchingMiss(ExchangeRate $exchangeRate): void
    {
        $this->connection->executeStatement(
            'DELETE FROM exchange_rate_lookup_misses '
            . 'WHERE requested_provider IS NOT DISTINCT FROM :requested_provider '
            . 'AND source_currency = :source_currency AND target_currency = :target_currency '
            . 'AND requested_rate_date = :requested_rate_date',
            $this->lookupParameters(
                $exchangeRate->getSourceCurrency(),
                $exchangeRate->getTargetCurrency(),
                $exchangeRate->getRequestedRateDate(),
                $exchangeRate->getRequestedProvider(),
            ),
        );
    }

    /** @return array<string, string|null> */
    private function lookupParameters(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
    ): array {
        return [
            'requested_provider' => $requestedProvider,
            'source_currency' => (string) $sourceCurrency,
            'target_currency' => (string) $targetCurrency,
            'requested_rate_date' => $this->formatDate($requestedRateDate),
        ];
    }

    /** @param array<string, mixed> $row */
    private function mapRow(array $row): ExchangeRate
    {
        return ExchangeRate::create(
            sourceCurrency: CurrencyCode::fromString((string) $row['source_currency']),
            targetCurrency: CurrencyCode::fromString((string) $row['target_currency']),
            rate: ExchangeRateValue::fromString((string) $row['rate']),
            requestedRateDate: $this->parseDate((string) $row['requested_rate_date']),
            rateDate: $this->parseDate((string) $row['rate_date']),
            publishedAt: $row['published_at'] === null ? null : $this->parseDateTime((string) $row['published_at']),
            requestedProvider: is_string($row['requested_provider']) ? $row['requested_provider'] : null,
            provider: (string) $row['provider'],
            retrievedAt: $this->parseDateTime((string) $row['retrieved_at']),
            method: $row['method'] === null ? null : ExchangeRateMethod::from((string) $row['method']),
            id: ExchangeRateId::fromString((string) $row['id']),
        );
    }

    private function formatDate(DateTimeImmutable $date): string
    {
        return $date->format('Y-m-d');
    }

    private function formatNullableDateTime(?DateTimeImmutable $date): ?string
    {
        return $date === null ? null : $this->formatDateTime($date);
    }

    private function formatDateTime(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function parseDate(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    private function parseDateTime(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}
