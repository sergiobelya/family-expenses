<?php

namespace App\Currency\Infrastructure\Persistence\Doctrine\Repository;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Domain\Entity\ExchangeRateLookupMiss;
use App\Currency\Domain\Repository\ExchangeRateLookupMissRepositoryInterface;
use App\Currency\Domain\ValueObject\ExchangeRateLookupMissId;
use App\Currency\Infrastructure\Persistence\Doctrine\ExchangeRateLookupLock;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use LogicException;

final readonly class DoctrineExchangeRateLookupMissRepository implements ExchangeRateLookupMissRepositoryInterface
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
    ): ?ExchangeRateLookupMiss {
        $row = $this->connection->fetchAssociative(
            'SELECT id, requested_provider, source_currency, target_currency, requested_rate_date, checked_at, expires_at '
            . 'FROM exchange_rate_lookup_misses '
            . 'WHERE requested_provider IS NOT DISTINCT FROM :requested_provider '
            . 'AND source_currency = :source_currency AND target_currency = :target_currency '
            . 'AND requested_rate_date = :requested_rate_date',
            $this->lookupParameters($sourceCurrency, $targetCurrency, $requestedRateDate, $requestedProvider),
        );

        return $row === false ? null : $this->mapRow($row);
    }

    #[\Override]
    public function save(ExchangeRateLookupMiss $lookupMiss): ?ExchangeRateLookupMiss
    {
        return $this->connection->transactional(fn(): ?ExchangeRateLookupMiss => $this->persist($lookupMiss));
    }

    private function persist(ExchangeRateLookupMiss $lookupMiss): ?ExchangeRateLookupMiss
    {
        $this->lookupLock->acquire(
            $lookupMiss->getRequestedProvider(),
            $lookupMiss->getSourceCurrency(),
            $lookupMiss->getTargetCurrency(),
            $lookupMiss->getRequestedRateDate(),
        );
        if ($this->hasNewerRate($lookupMiss)) {
            return null;
        }
        $id = $this->upsert($lookupMiss);

        return ExchangeRateLookupMiss::create(
            requestedProvider: $lookupMiss->getRequestedProvider(),
            sourceCurrency: $lookupMiss->getSourceCurrency(),
            targetCurrency: $lookupMiss->getTargetCurrency(),
            requestedRateDate: $lookupMiss->getRequestedRateDate(),
            checkedAt: $lookupMiss->getCheckedAt(),
            expiresAt: $lookupMiss->getExpiresAt(),
            id: ExchangeRateLookupMissId::fromString($id),
        );
    }

    private function hasNewerRate(ExchangeRateLookupMiss $lookupMiss): bool
    {
        $parameters = $this->lookupParameters(
            $lookupMiss->getSourceCurrency(),
            $lookupMiss->getTargetCurrency(),
            $lookupMiss->getRequestedRateDate(),
            $lookupMiss->getRequestedProvider(),
        );
        $parameters['checked_at'] = $this->formatDateTime($lookupMiss->getCheckedAt());

        return $this->connection->fetchOne(
            'SELECT 1 FROM exchange_rates '
            . 'WHERE requested_provider IS NOT DISTINCT FROM :requested_provider '
            . 'AND source_currency = :source_currency AND target_currency = :target_currency '
            . 'AND requested_rate_date = :requested_rate_date AND retrieved_at >= :checked_at',
            $parameters,
        ) !== false;
    }

    private function upsert(ExchangeRateLookupMiss $lookupMiss): string
    {
        $index = $lookupMiss->getRequestedProvider() === null
            ? '(source_currency, target_currency, requested_rate_date) WHERE requested_provider IS NULL'
            : '(requested_provider, source_currency, target_currency, requested_rate_date) WHERE requested_provider IS NOT NULL';
        $row = $this->connection->fetchAssociative(
            'INSERT INTO exchange_rate_lookup_misses '
            . '(id, requested_provider, source_currency, target_currency, requested_rate_date, checked_at, expires_at) '
            . 'VALUES (:id, :requested_provider, :source_currency, :target_currency, :requested_rate_date, :checked_at, :expires_at) '
            . 'ON CONFLICT ' . $index . ' DO UPDATE SET checked_at = EXCLUDED.checked_at, expires_at = EXCLUDED.expires_at '
            . 'RETURNING id',
            [
                'id' => (string) $lookupMiss->getId(),
                ...$this->missParameters($lookupMiss),
            ],
        );
        if ($row === false || !is_string($row['id'] ?? null)) {
            throw new LogicException('Failed to persist a confirmed exchange-rate lookup miss.');
        }

        return $row['id'];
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
            'requested_rate_date' => $requestedRateDate->format('Y-m-d'),
        ];
    }

    /** @return array<string, string|null> */
    private function missParameters(ExchangeRateLookupMiss $lookupMiss): array
    {
        return [
            ...$this->lookupParameters(
                $lookupMiss->getSourceCurrency(),
                $lookupMiss->getTargetCurrency(),
                $lookupMiss->getRequestedRateDate(),
                $lookupMiss->getRequestedProvider(),
            ),
            'checked_at' => $this->formatDateTime($lookupMiss->getCheckedAt()),
            'expires_at' => $this->formatDateTime($lookupMiss->getExpiresAt()),
        ];
    }

    /** @param array<string, mixed> $row */
    private function mapRow(array $row): ExchangeRateLookupMiss
    {
        return ExchangeRateLookupMiss::create(
            requestedProvider: is_string($row['requested_provider']) ? $row['requested_provider'] : null,
            sourceCurrency: CurrencyCode::fromString((string) $row['source_currency']),
            targetCurrency: CurrencyCode::fromString((string) $row['target_currency']),
            requestedRateDate: new DateTimeImmutable((string) $row['requested_rate_date'], new DateTimeZone('UTC')),
            checkedAt: $this->parseDateTime((string) $row['checked_at']),
            expiresAt: $this->parseDateTime((string) $row['expires_at']),
            id: ExchangeRateLookupMissId::fromString((string) $row['id']),
        );
    }

    private function formatDateTime(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function parseDateTime(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}
