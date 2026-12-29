<?php

declare(strict_types=1);

namespace App\Tests\Integration\Currency;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateId;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Currency\Domain\Entity\ExchangeRate;
use App\Currency\Infrastructure\Persistence\Doctrine\ExchangeRateLookupLock;
use App\Currency\Infrastructure\Persistence\Doctrine\Repository\DoctrineExchangeRateRepository;
use App\Tests\Integration\PostgreSql\ConcurrentPostgreSqlOperations;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use App\Tests\Integration\PostgreSql\PostgreSqlOperationContext;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;

final class ExchangeRateNaturalKeyUpsertIntegrationTest extends PostgreSqlIntegrationTestCase
{
    public function testConcurrentRatesForOneNaturalKeyConvergeToTheLatestValue(): void
    {
        $source = CurrencyCode::fromString('EUR');
        $target = CurrencyCode::fromString('PLN');
        $requestedDate = new DateTimeImmutable('2026-12-19T00:00:00+00:00');
        $saveRate = static function (
            Connection $connection,
            string $value,
            string $retrievedAt,
        ): string {
            $repository = new DoctrineExchangeRateRepository($connection, new ExchangeRateLookupLock($connection));
            $rate = ExchangeRate::create(
                sourceCurrency: CurrencyCode::fromString('EUR'),
                targetCurrency: CurrencyCode::fromString('PLN'),
                rate: ExchangeRateValue::fromString($value),
                requestedRateDate: new DateTimeImmutable('2026-12-19T00:00:00+00:00'),
                rateDate: new DateTimeImmutable('2026-12-19T00:00:00+00:00'),
                publishedAt: null,
                requestedProvider: null,
                provider: 'frankfurter',
                retrievedAt: new DateTimeImmutable($retrievedAt),
                id: ExchangeRateId::generate(),
            );

            return (string) $repository->save($rate)->getId();
        };

        $results = (new ConcurrentPostgreSqlOperations($this->database()))->run(
            static fn(Connection $connection, PostgreSqlOperationContext $context): array => [
                'id' => $saveRate($connection, '4.2500', '2026-12-20T12:00:00+00:00'),
            ],
            static fn(Connection $connection, PostgreSqlOperationContext $context): array => [
                'id' => $saveRate($connection, '4.3000', '2026-12-20T12:01:00+00:00'),
            ],
        );
        $repository = static::getContainer()->get(DoctrineExchangeRateRepository::class);
        $persisted = $repository->findByLookup($source, $target, $requestedDate, null);

        self::assertSame($results['first']['id'], $results['second']['id']);
        self::assertNotNull($persisted);
        self::assertSame('4.3000', (string) $persisted->getRate());
        self::assertSame(1, (int) $this->database()->connection()->fetchOne('SELECT COUNT(*) FROM exchange_rates'));
    }
}
