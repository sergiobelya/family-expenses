<?php

namespace App\Tests\Unit\Application\Family\Command;

use App\Family\Application\Command\CreateFamilyCommand;
use App\Family\Application\Command\CreateFamilyHandler;
use App\Family\Application\Command\CreateFamilyResult;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Entity\FamilyMember;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Domain\ValueObject\UserId;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

class CreateFamilyHandlerTest extends TestCase
{
    public function testCreateFamilySuccess(): void
    {
        $userId = new UserId(Uuid::v7());

        $savedFamily = null;
        $familyRepo = $this->createMock(FamilyRepositoryInterface::class);
        $familyRepo->expects($this->once())
            ->method('save')
            ->with(self::isInstanceOf(Family::class))
            ->willReturnCallback(static function (Family $family) use (&$savedFamily): void {
                $savedFamily = $family;
            });

        $memberRepo = $this->createMock(FamilyMemberRepositoryInterface::class);
        $memberRepo->expects($this->once())->method('save')->with($this->isInstanceOf(FamilyMember::class));

        $handler = new CreateFamilyHandler(
            $familyRepo,
            $memberRepo,
            $this->createMock(CommandExecutionStoreInterface::class),
        );

        $command = new CreateFamilyCommand(
            userId: $userId,
            name: 'Our Family',
            timezone: 'Europe/Kyiv',
            defaultExpenseCurrency: 'UAH',
            reportingCurrency: 'USD',
            defaultExchangeRateProvider: 'nbp',
        );

        $result = $handler($command);

        $this->assertInstanceOf(CreateFamilyResult::class, $result);
        self::assertNotNull($savedFamily);
        $this->assertTrue($savedFamily->getId()->equals($result->familyId));
        $this->assertSame('Our Family', $result->familyName);
        $this->assertSame('Europe/Kyiv', (string) $savedFamily->getTimezone());
        $this->assertSame('UAH', (string) $savedFamily->getDefaultExpenseCurrency());
        $this->assertSame('USD', (string) $savedFamily->getReportingCurrency());
        $this->assertSame('NBP', $savedFamily->getDefaultExchangeRateProvider()?->id);
    }
}
