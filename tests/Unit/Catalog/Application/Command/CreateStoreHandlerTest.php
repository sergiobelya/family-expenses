<?php

namespace App\Tests\Unit\Catalog\Application\Command;

use App\Catalog\Domain\Entity\StoreAlias;
use App\Catalog\Domain\ValueObject\StoreName;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Catalog\Application\CatalogAccess;
use App\Catalog\Application\Command\CreateStoreCommand;
use App\Catalog\Application\Command\CreateStoreHandler;
use App\Catalog\Application\FamilyCatalogLockInterface;
use App\Catalog\Domain\Entity\Store;
use App\Catalog\Domain\Exception\CatalogNameConflictException;
use App\Catalog\Domain\Repository\CatalogRepositoryInterface;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class CreateStoreHandlerTest extends TestCase
{
    public function testCreatesStoreAfterFamilyLockAndMembershipValidation(): void
    {
        $familyId = Uuid::v7();
        $userId = Uuid::v7();
        $catalog = $this->createMock(CatalogRepositoryInterface::class);
        $lock = $this->createMock(FamilyCatalogLockInterface::class);
        $lock->expects(self::once())->method('lockFamily')->with(new FamilyId($familyId));
        $catalog->method('findStoreByDedupeKey')->with(new FamilyId($familyId), 'biedronka')->willReturn(null);
        $catalog->method('findStoreAliasByDedupeKey')->with(new FamilyId($familyId), 'biedronka')->willReturn(null);
        $catalog->expects(self::once())->method('saveStore')->with(self::callback(
            static fn(Store $store): bool => $store->getFamilyId()->equals(new FamilyId($familyId))
                && (string) $store->getName() === 'Biedronka'
                && $store->getDedupeKey() === 'biedronka',
        ));

        $members = $this->createMock(FamilyMemberRepositoryInterface::class);
        $members->expects(self::exactly(2))->method('isMember')->with(new FamilyId($familyId), new UserId($userId))->willReturn(true);
        $handler = new CreateStoreHandler($catalog, new CatalogAccess($members, $lock));

        $store = $handler(new CreateStoreCommand(new FamilyId($familyId), new UserId($userId), ' Biedronka '));

        self::assertSame('Biedronka', (string) $store->getName());
    }

    public function testRejectsStoreNameThatConflictsWithAlias(): void
    {
        $familyId = Uuid::v7();
        $userId = Uuid::v7();
        $userId2 = Uuid::v7();
        $existingStore = Store::create(new FamilyId($familyId), StoreName::fromString('Market'), new UserId($userId2));
        $alias = StoreAlias::create(
            new FamilyId($familyId),
            $existingStore,
            StoreName::fromString('Biedronka'),
        );
        $catalog = $this->createMock(CatalogRepositoryInterface::class);
        $catalog->method('findStoreByDedupeKey')->willReturn(null);
        $catalog->method('findStoreAliasByDedupeKey')->willReturn($alias);
        $members = $this->createMock(FamilyMemberRepositoryInterface::class);
        $members->method('isMember')->willReturn(true);
        $lock = $this->createMock(FamilyCatalogLockInterface::class);
        $handler = new CreateStoreHandler($catalog, new CatalogAccess($members, $lock));

        $this->expectException(CatalogNameConflictException::class);
        $handler(new CreateStoreCommand(new FamilyId($familyId), new UserId($userId), 'Biedronka'));
    }
}
