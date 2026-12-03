<?php

namespace App\Tests\Unit\Expense\Infrastructure\Persistence\Doctrine;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Expense\Domain\Entity\ExpenseCategory;
use App\Expense\Domain\Entity\ExpenseStore;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

final class ReadonlyReferenceEntityLazyLoadingTest extends TestCase
{
    public function testStoreCanBeHydratedAfterItsIdentifierWasAssignedToALazyGhost(): void
    {
        $id = StoreId::generate();
        $store = $this->createLazyReference(
            ExpenseStore::class,
            $id,
            StoreId::fromString((string) $id),
            FamilyId::generate(),
            'Aldi',
        );

        self::assertInstanceOf(ExpenseStore::class, $store);
        self::assertSame('Aldi', $store->getName());
        self::assertSame((string) $id, (string) $store->getId());
    }

    public function testCategoryCanBeHydratedAfterItsIdentifierWasAssignedToALazyGhost(): void
    {
        $id = CategoryId::generate();
        $category = $this->createLazyReference(
            ExpenseCategory::class,
            $id,
            CategoryId::fromString((string) $id),
            FamilyId::generate(),
            'Food',
        );

        self::assertInstanceOf(ExpenseCategory::class, $category);
        self::assertSame('Food', $category->getName());
        self::assertSame((string) $id, (string) $category->getId());
    }

    /**
     * @param class-string<ExpenseStore|ExpenseCategory> $entityClass
     */
    private function createLazyReference(
        string $entityClass,
        StoreId|CategoryId $id,
        StoreId|CategoryId $hydratedId,
        FamilyId $familyId,
        string $name,
    ): object {
        $idProperty = new ReflectionProperty($entityClass, 'id');
        $nameProperty = new ReflectionProperty($entityClass, 'name');
        $familyIdProperty = new ReflectionProperty($entityClass, 'familyId');
        $entity = new ReflectionClass($entityClass)->newLazyGhost(
            static function (object $entity) use ($idProperty, $nameProperty, $familyIdProperty, $hydratedId, $name, $familyId): void {
                $idProperty->setRawValue($entity, $hydratedId);
                $nameProperty->setRawValue($entity, $name);
                $familyIdProperty->setRawValue($entity, $familyId);
            },
        );
        $idProperty->setRawValueWithoutLazyInitialization($entity, $id);

        return $entity;
    }
}
