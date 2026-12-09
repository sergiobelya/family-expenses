<?php

namespace App\Tests\Unit\Currency\Infrastructure\Persistence\Doctrine\Repository;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Currency\Domain\Entity\ExchangeRateLookupMiss;
use App\Currency\Infrastructure\Persistence\Doctrine\ExchangeRateLookupLock;
use App\Currency\Infrastructure\Persistence\Doctrine\Repository\DoctrineExchangeRateLookupMissRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class DoctrineExchangeRateLookupMissRepositoryTest extends TestCase
{
    public function testPersistsExpiryAndKeepsBlendedScopeSeparate(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactional')->willReturnCallback(static fn(callable $callback): mixed => $callback());
        $connection->expects(self::exactly(2))
            ->method('fetchOne')
            ->willReturnCallback(static function (string $query, array $parameters): mixed {
                if (str_contains($query, 'pg_advisory_xact_lock')) {
                    self::assertSame(
                        ['resource' => 'exchange-rate:[null,"EUR","USD","2026-12-05"]'],
                        $parameters,
                    );

                    return null;
                }

                self::assertStringContainsString('FROM exchange_rates', $query);
                self::assertNull($parameters['requested_provider']);

                return false;
            });
        $connection->expects(self::once())
            ->method('fetchAssociative')
            ->with(
                self::logicalAnd(
                    self::stringContains('ON CONFLICT (source_currency, target_currency, requested_rate_date)'),
                    self::stringContains('WHERE requested_provider IS NULL'),
                ),
                self::callback(
                    static fn(array $parameters): bool
                    => $parameters['checked_at'] === '2026-12-06 12:00:00'
                    && $parameters['expires_at'] === '2026-12-07 12:00:00'
                    && $parameters['requested_provider'] === null,
                ),
            )
            ->willReturn(['id' => '019ba2a3-4f13-7b6e-9fd9-aee42d90a6d1']);

        $miss = $this->createMiss();
        $saved = (new DoctrineExchangeRateLookupMissRepository(
            $connection,
            new ExchangeRateLookupLock($connection),
        ))->save($miss);

        self::assertNotNull($saved);
        self::assertSame('2026-12-07T12:00:00+00:00', $saved->getExpiresAt()->format('Y-m-d\TH:i:sP'));
        self::assertNull($saved->getRequestedProvider());
    }

    public function testDoesNotStoreMissWhenTheExactPositiveRateAlreadyExists(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactional')->willReturnCallback(static fn(callable $callback): mixed => $callback());
        $connection->expects(self::exactly(2))
            ->method('fetchOne')
            ->willReturnOnConsecutiveCalls(null, '1');
        $connection->expects(self::never())->method('fetchAssociative');

        $saved = (new DoctrineExchangeRateLookupMissRepository(
            $connection,
            new ExchangeRateLookupLock($connection),
        ))->save($this->createMiss());

        self::assertNull($saved);
    }

    private function createMiss(): ExchangeRateLookupMiss
    {
        return ExchangeRateLookupMiss::create(
            requestedProvider: null,
            sourceCurrency: CurrencyCode::fromString('EUR'),
            targetCurrency: CurrencyCode::fromString('USD'),
            requestedRateDate: new DateTimeImmutable('2026-12-05'),
            checkedAt: new DateTimeImmutable('2026-12-06T12:00:00+00:00'),
            expiresAt: new DateTimeImmutable('2026-12-07T12:00:00+00:00'),
        );
    }
}
