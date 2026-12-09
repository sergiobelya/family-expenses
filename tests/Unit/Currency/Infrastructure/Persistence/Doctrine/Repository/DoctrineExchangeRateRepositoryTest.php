<?php

namespace App\Tests\Unit\Currency\Infrastructure\Persistence\Doctrine\Repository;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Domain\Entity\ExchangeRate;
use App\Currency\Domain\ValueObject\ExchangeRateMethod;
use App\Currency\Domain\ValueObject\ExchangeRateValue;
use App\Currency\Infrastructure\Persistence\Doctrine\ExchangeRateLookupLock;
use App\Currency\Infrastructure\Persistence\Doctrine\Repository\DoctrineExchangeRateRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class DoctrineExchangeRateRepositoryTest extends TestCase
{
    public function testFindsAnExactProviderScopedLookupAndPreservesDecimalPrecision(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('fetchAssociative')
            ->with(
                self::stringContains('requested_rate_date = :requested_rate_date'),
                [
                    'requested_provider' => 'nbp',
                    'source_currency' => 'EUR',
                    'target_currency' => 'USD',
                    'requested_rate_date' => '2026-12-05',
                ],
            )
            ->willReturn([
                'id' => '019ba2a3-4f13-7b6e-9fd9-aee42d90a6d1',
                'source_currency' => 'EUR',
                'target_currency' => 'USD',
                'rate' => '1.123456789012345678901234567890123456789',
                'requested_rate_date' => '2026-12-05',
                'rate_date' => '2026-12-04',
                'published_at' => null,
                'requested_provider' => 'nbp',
                'provider' => 'NBP',
                'retrieved_at' => '2026-12-06 12:00:00',
                'method' => 'direct',
            ]);

        $rate = (new DoctrineExchangeRateRepository($connection, new ExchangeRateLookupLock($connection)))
            ->findByLookup(
                CurrencyCode::fromString('EUR'),
                CurrencyCode::fromString('USD'),
                new DateTimeImmutable('2026-12-05T23:59:00+00:00'),
                'nbp',
            );

        self::assertNotNull($rate);
        self::assertSame('1.123456789012345678901234567890123456789', (string) $rate->getRate());
        self::assertSame('2026-12-05', $rate->getRequestedRateDate()->format('Y-m-d'));
        self::assertSame('2026-12-04', $rate->getRateDate()->format('Y-m-d'));
        self::assertSame(ExchangeRateMethod::DIRECT, $rate->getMethod());
    }

    public function testSavesProviderScopedRateAndRemovesItsMatchingMissAtomically(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('transactional')
            ->willReturnCallback(static fn(callable $callback): mixed => $callback());
        $connection->expects(self::once())
            ->method('fetchOne')
            ->with(
                self::stringContains('pg_advisory_xact_lock'),
                ['resource' => 'exchange-rate:["nbp","EUR","USD","2026-12-05"]'],
            )
            ->willReturn(null);
        $connection->expects(self::once())
            ->method('fetchAssociative')
            ->with(
                self::logicalAnd(
                    self::stringContains('ON CONFLICT (requested_provider, source_currency, target_currency, requested_rate_date)'),
                    self::stringContains('WHERE requested_provider IS NOT NULL'),
                ),
                self::callback(static fn(array $parameters): bool => $parameters['rate'] === '1.000000000000000000000001'),
            )
            ->willReturn(['id' => '019ba2a3-4f13-7b6e-9fd9-aee42d90a6d1']);
        $connection->expects(self::once())
            ->method('executeStatement')
            ->with(
                self::stringContains('DELETE FROM exchange_rate_lookup_misses'),
                [
                    'requested_provider' => 'nbp',
                    'source_currency' => 'EUR',
                    'target_currency' => 'USD',
                    'requested_rate_date' => '2026-12-05',
                ],
            )
            ->willReturn(1);

        $saved = (new DoctrineExchangeRateRepository($connection, new ExchangeRateLookupLock($connection)))
            ->save($this->createRate('nbp'));

        self::assertSame('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d1', (string) $saved->getId());
        self::assertSame('1.000000000000000000000001', (string) $saved->getRate());
    }

    public function testStaleLookupDoesNotOverwriteNewerCachedRate(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactional')->willReturnCallback(static fn(callable $callback): mixed => $callback());
        $connection->method('fetchOne')->willReturn(null);
        $storedRow = [
            'id' => '019ba2a3-4f13-7b6e-9fd9-aee42d90a6d1',
            'source_currency' => 'EUR',
            'target_currency' => 'USD',
            'rate' => '1.234567890123456789',
            'requested_rate_date' => '2026-12-05',
            'rate_date' => '2026-12-05',
            'published_at' => null,
            'requested_provider' => 'nbp',
            'provider' => 'NBP',
            'retrieved_at' => '2026-12-06 13:00:00',
            'method' => 'direct',
        ];
        $fetchCount = 0;
        $upsertSql = null;
        $connection->expects(self::exactly(2))
            ->method('fetchAssociative')
            ->willReturnCallback(static function (string $sql, array $parameters) use (
                &$fetchCount,
                &$upsertSql,
                $storedRow,
            ): array|false {
                ++$fetchCount;
                if ($fetchCount === 1) {
                    $upsertSql = $sql;

                    return false;
                }

                return $storedRow;
            });
        $connection->expects(self::once())
            ->method('executeStatement')
            ->with(self::stringContains('DELETE FROM exchange_rate_lookup_misses'))
            ->willReturn(0);

        $saved = (new DoctrineExchangeRateRepository($connection, new ExchangeRateLookupLock($connection)))
            ->save($this->createRate('nbp'));

        self::assertNotNull($upsertSql);
        self::assertStringContainsString(
            'WHERE exchange_rates.retrieved_at <= EXCLUDED.retrieved_at',
            $upsertSql,
        );
        self::assertSame('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d1', (string) $saved->getId());
        self::assertSame('1.234567890123456789', (string) $saved->getRate());
        self::assertSame('2026-12-06 13:00:00', $saved->getRetrievedAt()->format('Y-m-d H:i:s'));
    }

    public function testUsesTheBlendedScopeIndexForNullProvider(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactional')->willReturnCallback(static fn(callable $callback): mixed => $callback());
        $connection->method('fetchOne')->willReturn(null);
        $connection->expects(self::once())
            ->method('fetchAssociative')
            ->with(
                self::logicalAnd(
                    self::stringContains('ON CONFLICT (source_currency, target_currency, requested_rate_date)'),
                    self::stringContains('WHERE requested_provider IS NULL'),
                ),
                self::anything(),
            )
            ->willReturn(['id' => '019ba2a3-4f13-7b6e-9fd9-aee42d90a6d1']);
        $connection->expects(self::once())->method('executeStatement')->willReturn(0);

        $saved = (new DoctrineExchangeRateRepository($connection, new ExchangeRateLookupLock($connection)))
            ->save($this->createRate(null));

        self::assertNull($saved->getRequestedProvider());
    }

    private function createRate(?string $requestedProvider): ExchangeRate
    {
        return ExchangeRate::create(
            sourceCurrency: CurrencyCode::fromString('EUR'),
            targetCurrency: CurrencyCode::fromString('USD'),
            rate: ExchangeRateValue::fromString('1.000000000000000000000001'),
            requestedRateDate: new DateTimeImmutable('2026-12-05'),
            rateDate: new DateTimeImmutable('2026-12-04'),
            publishedAt: null,
            requestedProvider: $requestedProvider,
            provider: $requestedProvider === null ? 'frankfurter' : 'NBP',
            retrievedAt: new DateTimeImmutable('2026-12-06T12:00:00+00:00'),
            method: ExchangeRateMethod::DIRECT,
        );
    }
}
