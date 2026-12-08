<?php

namespace App\Tests\Unit\Family\Infrastructure\Persistence\Doctrine\Repository;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Family\Domain\Entity\Family;
use App\Family\Infrastructure\Persistence\Doctrine\Repository\FamilyRepository;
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
}
