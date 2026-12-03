<?php

namespace App\Tests\Unit\Expense\Infrastructure\Persistence\Doctrine\Repository;

use App\Core\Application\Pagination\PaginationCursorStoreInterface;
use App\Core\Application\Pagination\PaginationRequest;
use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\UserId;
use App\Core\Infrastructure\Pagination\Doctrine\DoctrineDbalKeysetPaginator;
use App\Core\Infrastructure\Pagination\Doctrine\DoctrineKeysetQueryBuilder;
use App\Expense\Application\Query\ExpenseHistoryFilters;
use App\Expense\Infrastructure\Persistence\Doctrine\Repository\DoctrineExpenseHistoryReadRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class DoctrineExpenseHistoryReadRepositoryTest extends TestCase
{
    public function testBuildsFamilyScopedKeysetQueryWithAllSearchFilters(): void
    {
        $familyId = FamilyId::generate();
        $storeIds = [StoreId::generate(), StoreId::generate()];
        $categoryIds = [CategoryId::generate(), CategoryId::generate()];
        $connection = $this->createMock(Connection::class);
        $connection->method('createQueryBuilder')
            ->willReturnCallback(fn(): QueryBuilder => new QueryBuilder($connection));
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $connection->expects(self::once())
            ->method('executeQuery')
            ->willReturnCallback(function (string $sql, array $parameters) use ($familyId, $storeIds, $categoryIds): Result {
                self::assertStringContainsString('e.deleted_at IS NULL', $sql);
                self::assertStringContainsString('e.store_id IN (:store_ids)', $sql);
                self::assertStringContainsString('ea.category_id IN (:category_ids)', $sql);
                self::assertStringContainsString('e.purchase_date >= :purchase_date_from', $sql);
                self::assertStringContainsString('e.purchase_date <= :purchase_date_to', $sql);
                self::assertStringContainsString('e.currency = :currency', $sql);
                self::assertStringContainsString('CAST(e.amount AS DECIMAL(20,0)) >= :amount_from', $sql);
                self::assertStringContainsString('CAST(e.amount AS DECIMAL(20,0)) <= :amount_to', $sql);
                self::assertStringContainsString('"e"."family_id" = :__page_family', $sql);
                self::assertStringContainsString('"e"."purchase_date" DESC, "e"."id" DESC', $sql);
                self::assertStringNotContainsString(' OFFSET ', $sql);
                self::assertSame($familyId->toRfc4122(), $parameters['__page_family']);
                self::assertSame(array_map(static fn(StoreId $id): string => $id->toRfc4122(), $storeIds), $parameters['store_ids']);
                self::assertSame(array_map(static fn(CategoryId $id): string => $id->toRfc4122(), $categoryIds), $parameters['category_ids']);
                self::assertSame('PLN', $parameters['currency']);
                self::assertSame('100', $parameters['amount_from']);
                self::assertSame('5000', $parameters['amount_to']);

                $result = $this->createMock(Result::class);
                $result->method('fetchAllAssociative')->willReturn([]);

                return $result;
            });

        $paginator = new DoctrineDbalKeysetPaginator(
            $connection,
            $this->createMock(PaginationCursorStoreInterface::class),
            new ArrayAdapter(),
            new DoctrineKeysetQueryBuilder($connection),
        );
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('createQueryBuilder');
        $readRepository = new DoctrineExpenseHistoryReadRepository($connection, $entityManager, $paginator);

        $page = $readRepository->paginate(
            $familyId,
            UserId::generate(),
            new PaginationRequest(20),
            new ExpenseHistoryFilters(
                storeIds: $storeIds,
                categoryIds: $categoryIds,
                purchaseDateFrom: new \DateTimeImmutable('2026-11-01 00:00:00'),
                purchaseDateTo: new \DateTimeImmutable('2026-11-30 23:59:59'),
                amountFromMinorUnits: '100',
                amountToMinorUnits: '5000',
                currency: 'PLN',
            ),
        );

        self::assertSame([], $page->items);
        self::assertSame(1, $page->pageNumber);
        self::assertNull($page->totalCount);
    }

    public function testFindCurrenciesByLastPurchaseReturnsOnlyActiveFamilyCurrenciesInLastUseOrder(): void
    {
        $familyId = FamilyId::generate();
        $connection = $this->createMock(Connection::class);
        $result = $this->createMock(Result::class);
        $connection->expects(self::once())
            ->method('executeQuery')
            ->willReturnCallback(function (string $sql, array $parameters) use ($familyId, $result): Result {
                self::assertStringContainsString('e.family_id = CAST(:familyId AS UUID)', $sql);
                self::assertStringContainsString('e.deleted_at IS NULL', $sql);
                self::assertStringContainsString('GROUP BY e.currency', $sql);
                self::assertStringContainsString('ORDER BY MAX(e.purchase_date) DESC, e.currency ASC', $sql);
                self::assertSame(['familyId' => (string) $familyId], $parameters);

                return $result;
            });
        $result->expects(self::once())->method('fetchAllAssociative')->willReturn([
            ['currency' => 'EUR'],
            ['currency' => 'PLN'],
        ]);
        $paginator = new DoctrineDbalKeysetPaginator(
            $connection,
            $this->createMock(PaginationCursorStoreInterface::class),
            new ArrayAdapter(),
            new DoctrineKeysetQueryBuilder($connection),
        );
        $repository = new DoctrineExpenseHistoryReadRepository(
            $connection,
            $this->createMock(EntityManagerInterface::class),
            $paginator,
        );

        self::assertEquals(
            [CurrencyCode::fromString('EUR'), CurrencyCode::fromString('PLN')],
            $repository->findCurrenciesByLastPurchase($familyId),
        );
    }
}
