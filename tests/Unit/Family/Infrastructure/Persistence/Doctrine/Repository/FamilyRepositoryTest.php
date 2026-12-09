<?php

namespace App\Tests\Unit\Family\Infrastructure\Persistence\Doctrine\Repository;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Family\Domain\Entity\Family;
use App\Family\Infrastructure\Persistence\Doctrine\Repository\FamilyRepository;
use App\Family\Domain\ValueObject\FamilyExpenseWriteSettings;
use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FamilyRepository::class)]
final class FamilyRepositoryTest extends TestCase
{
    public function testReadsReportingCurrencyUnderShareLock(): void
    {
        $familyId = FamilyId::generate();
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('fetchOne')
            ->with(
                self::stringContains('FOR SHARE'),
                ['id' => $familyId->toRfc4122()],
            )
            ->willReturn('USD');
        $entityRepository = $this->createMock(EntityRepository::class);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->with(Family::class)->willReturn($entityRepository);

        $currency = (new FamilyRepository($entityManager, $connection))->findReportingCurrencyForExpenseWrite($familyId);

        self::assertEquals(CurrencyCode::fromString('USD'), $currency);
    }

    public function testReadsAllExpenseWriteSettingsUnderShareLock(): void
    {
        $familyId = FamilyId::generate();
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('fetchAssociative')
            ->with(
                self::stringContains('FOR SHARE'),
                ['id' => $familyId->toRfc4122()],
            )
            ->willReturn([
                'reporting_currency' => 'EUR',
                'timezone' => 'Europe/Warsaw',
                'default_exchange_rate_provider' => 'ecb',
            ]);
        $entityRepository = $this->createMock(EntityRepository::class);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->with(Family::class)->willReturn($entityRepository);

        $settings = (new FamilyRepository($entityManager, $connection))->findExpenseWriteSettings($familyId);

        self::assertEquals(new FamilyExpenseWriteSettings(
            CurrencyCode::fromString('EUR'),
            Timezone::fromString('Europe/Warsaw'),
            ExchangeRateProvider::fromString('ecb'),
        ), $settings);
    }
}
