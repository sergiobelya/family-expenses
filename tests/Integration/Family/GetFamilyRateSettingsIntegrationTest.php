<?php

declare(strict_types=1);

namespace App\Tests\Integration\Family;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use App\Family\Application\Api\FamilyRateSettingsView;
use App\Family\Application\Api\GetFamilyRateSettingsQuery;
use App\Family\Application\Query\GetFamilyRateSettingsHandler;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Infrastructure\Persistence\Doctrine\Repository\FamilyRepository;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

final class GetFamilyRateSettingsIntegrationTest extends PostgreSqlIntegrationTestCase
{
    public function testQueryReadsCurrentSettingsWhenFamilyIsAlreadyManagedByTheOrm(): void
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        if (!$entityManager instanceof EntityManagerInterface) {
            throw new RuntimeException('The configured manager is not a Doctrine ORM entity manager.');
        }

        $family = Family::create(
            name: 'Rate settings integration family',
            timezone: Timezone::fromString('UTC'),
            defaultExpenseCurrency: CurrencyCode::fromString('USD'),
            reportingCurrency: CurrencyCode::fromString('USD'),
            defaultExchangeRateProvider: ExchangeRateProvider::fromString('NBP'),
        );
        $entityManager->persist($family);
        $entityManager->flush();

        $familyMembers = $this->createMock(FamilyMemberRepositoryInterface::class);
        $familyMembers->method('isMember')->willReturn(true);
        $handler = new GetFamilyRateSettingsHandler(
            new FamilyRepository($entityManager, $entityManager->getConnection()),
            $familyMembers,
        );
        $query = new GetFamilyRateSettingsQuery($family->getId(), UserId::generate());

        self::assertEquals(new FamilyRateSettingsView('USD', 'UTC', 'NBP'), $handler($query));

        $entityManager->getConnection()->executeStatement(
            'UPDATE families SET reporting_currency = :currency, timezone = :timezone, '
            . 'default_exchange_rate_provider = :provider WHERE id = :id',
            [
                'currency' => 'EUR',
                'timezone' => 'Europe/Warsaw',
                'provider' => 'ECB',
                'id' => $family->getId()->toRfc4122(),
            ],
        );

        self::assertEquals(new FamilyRateSettingsView('EUR', 'Europe/Warsaw', 'ECB'), $handler($query));
    }
}
