<?php

namespace App\Currency\Infrastructure\Persistence\Doctrine;

use App\Core\Domain\ValueObject\CurrencyCode;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;

final readonly class ExchangeRateLookupLock
{
    public function __construct(private Connection $connection) {}

    public function acquire(
        ?string $requestedProvider,
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
    ): void {
        $key = json_encode([
            $requestedProvider,
            (string) $sourceCurrency,
            (string) $targetCurrency,
            $requestedRateDate->format('Y-m-d'),
        ], JSON_THROW_ON_ERROR);

        $this->connection->fetchOne(
            'SELECT pg_advisory_xact_lock(hashtextextended(:resource, 0))',
            ['resource' => 'exchange-rate:' . $key],
        );
    }
}
