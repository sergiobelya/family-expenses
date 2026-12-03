<?php

namespace App\Tests\Unit\Presentation\Telegram\Pagination;

use App\Core\Application\Pagination\KeysetCursor;
use App\Core\Application\Pagination\KeysetDefinition;
use App\Core\Application\Pagination\KeysetOrder;
use App\Core\Application\Pagination\PaginationCursorStoreInterface;
use App\Core\Application\Pagination\PaginationRequest;
use App\Core\Application\Pagination\PaginationScope;
use App\Core\Application\Pagination\PaginationSortDirection;
use App\Core\Application\Pagination\StalePaginationCursorException;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Core\Infrastructure\Pagination\Doctrine\DoctrineDbalKeysetPaginator;
use App\Core\Infrastructure\Pagination\Doctrine\DoctrineKeysetQueryBuilder;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

#[CoversClass(DoctrineDbalKeysetPaginator::class)]
#[CoversClass(DoctrineKeysetQueryBuilder::class)]
final class DoctrineDbalKeysetPaginatorTest extends TestCase
{
    public function testRejectsStaleOrOutOfScopeCursorInsteadOfStartingOver(): void
    {
        $familyId = FamilyId::generate();
        $scope = new PaginationScope($familyId, UserId::generate(), 'filters', 'sort');
        $cursorStore = $this->createMock(PaginationCursorStoreInterface::class);
        $cursorStore
            ->expects(self::once())
            ->method('load')
            ->with('stale-token', $scope)
            ->willReturn(null);
        $connection = $this->createMock(Connection::class);
        $paginator = new DoctrineDbalKeysetPaginator(
            $connection,
            $cursorStore,
            new ArrayAdapter(),
            new DoctrineKeysetQueryBuilder($connection),
        );

        $this->expectException(StalePaginationCursorException::class);
        $paginator->paginate(
            $this->expenseQuery($connection),
            new KeysetDefinition('e.family_id', [
                new KeysetOrder('e.id', 'cursor_id', PaginationSortDirection::ASC, true),
            ]),
            $scope,
            new PaginationRequest(10, 'stale-token'),
        );
    }

    public function testUsesStableFamilyScopedKeysetForNextAndPreviousPages(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $scope = new PaginationScope($familyId, $userId, 'all-expenses', 'purchase-date-desc');
        $cursorStore = new RecordingPaginationCursorStore();
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $rows = [
            [
                'id' => 'expense-3',
                'cursor_date' => '2026-03-01',
                'cursor_id' => 'expense-3',
            ],
            [
                'id' => 'expense-2',
                'cursor_date' => '2026-03-01',
                'cursor_id' => 'expense-2',
            ],
            [
                'id' => 'expense-1',
                'cursor_date' => '2026-02-01',
                'cursor_id' => 'expense-1',
            ],
        ];
        $nextRows = [
            [
                'id' => 'expense-1',
                'cursor_date' => '2026-02-01',
                'cursor_id' => 'expense-1',
            ],
        ];
        $previousRows = [
            [
                'id' => 'expense-2',
                'cursor_date' => '2026-03-01',
                'cursor_id' => 'expense-2',
            ],
            [
                'id' => 'expense-3',
                'cursor_date' => '2026-03-01',
                'cursor_id' => 'expense-3',
            ],
        ];
        /** @var list<array{0: string, 1: array<array-key, mixed>, 2: array<array-key, mixed>}> $capturedQueries */
        $capturedQueries = [];
        $connection
            ->expects(self::exactly(3))
            ->method('executeQuery')
            ->willReturnCallback(function (string $sql, array $parameters, array $types) use (
                &$capturedQueries,
                $rows,
                $nextRows,
                $previousRows,
            ): Result {
                $capturedQueries[] = [$sql, $parameters, $types];
                $result = $this->createMock(Result::class);
                $result->method('fetchAllAssociative')->willReturn(
                    match (count($capturedQueries)) {
                        1 => $rows,
                        2 => $nextRows,
                        3 => $previousRows,
                        default => throw new \LogicException('Unexpected keyset query.'),
                    },
                );

                return $result;
            });

        $paginator = new DoctrineDbalKeysetPaginator(
            $connection,
            $cursorStore,
            new ArrayAdapter(),
            new DoctrineKeysetQueryBuilder($connection),
        );
        $definition = new KeysetDefinition('e.family_id', [
            new KeysetOrder('e.purchase_date', 'cursor_date', PaginationSortDirection::DESC),
            new KeysetOrder('e.id', 'cursor_id', PaginationSortDirection::DESC, true),
        ]);
        $firstPage = $paginator->paginate(
            $this->expenseQuery($connection),
            $definition,
            $scope,
            new PaginationRequest(2),
        );

        self::assertSame(['expense-3', 'expense-2'], array_column($firstPage->items, 'id'));
        self::assertSame(1, $firstPage->pageNumber);
        self::assertFalse($firstPage->hasPrevious);
        self::assertTrue($firstPage->hasNext);
        $firstQuery = self::capturedQuery($capturedQueries, 0);
        self::assertStringContainsString('"e"."family_id" = :__page_family', $firstQuery[0]);
        self::assertStringContainsString(
            'WHERE (e.deleted_at IS NULL OR e.id = :include_deleted) AND ("e"."family_id" = :__page_family)',
            $firstQuery[0],
        );
        self::assertStringContainsString('"e"."purchase_date" DESC, "e"."id" DESC', $firstQuery[0]);
        self::assertStringNotContainsString(' OFFSET ', $firstQuery[0]);
        self::assertSame($familyId->toRfc4122(), $firstQuery[1]['__page_family'] ?? null);

        $secondPage = $paginator->paginate(
            $this->expenseQuery($connection),
            $definition,
            $scope,
            new PaginationRequest(2, $firstPage->nextCursor),
        );

        self::assertSame(['expense-1'], array_column($secondPage->items, 'id'));
        self::assertSame(2, $secondPage->pageNumber);
        self::assertTrue($secondPage->hasPrevious);
        self::assertFalse($secondPage->hasNext);
        $secondQuery = self::capturedQuery($capturedQueries, 1);
        self::assertStringContainsString('"e"."purchase_date" < :__page_cursor_0', $secondQuery[0]);
        self::assertStringContainsString(
            ' OR ("e"."purchase_date" = :__page_cursor_0 AND "e"."id" < :__page_cursor_1)',
            $secondQuery[0],
        );

        $firstPageAgain = $paginator->paginate(
            $this->expenseQuery($connection),
            $definition,
            $scope,
            new PaginationRequest(2, $secondPage->previousCursor),
        );

        self::assertSame(['expense-3', 'expense-2'], array_column($firstPageAgain->items, 'id'));
        self::assertSame(1, $firstPageAgain->pageNumber);
        self::assertFalse($firstPageAgain->hasPrevious);
        self::assertTrue($firstPageAgain->hasNext);
        self::assertStringContainsString(
            '"e"."purchase_date" ASC, "e"."id" ASC',
            self::capturedQuery($capturedQueries, 2)[0],
        );
    }

    public function testCachesTotalCountByFamilyAndFiltersButNotSortOrder(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $scope = new PaginationScope($familyId, $userId, 'same-filters', 'sort-a');
        $otherSortScope = new PaginationScope($familyId, $userId, 'same-filters', 'sort-b');
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $countQueries = 0;
        $connection
            ->expects(self::exactly(3))
            ->method('executeQuery')
            ->willReturnCallback(function (string $sql) use (&$countQueries): Result {
                $result = $this->createMock(Result::class);
                if (str_starts_with($sql, 'SELECT COUNT(*) FROM (')) {
                    ++$countQueries;
                    $result->method('fetchOne')->willReturn('7');
                    return $result;
                }

                $result->method('fetchAllAssociative')->willReturn([]);

                return $result;
            });
        $paginator = new DoctrineDbalKeysetPaginator(
            $connection,
            new RecordingPaginationCursorStore(),
            new ArrayAdapter(),
            new DoctrineKeysetQueryBuilder($connection),
        );
        $definition = new KeysetDefinition('e.family_id', [
            new KeysetOrder('e.id', 'cursor_id', PaginationSortDirection::ASC, true),
        ]);

        $firstPage = $paginator->paginate(
            $this->expenseQuery($connection),
            $definition,
            $scope,
            new PaginationRequest(2),
            true,
        );
        $otherSortPage = $paginator->paginate(
            $this->expenseQuery($connection),
            $definition,
            $otherSortScope,
            new PaginationRequest(2),
            true,
        );

        self::assertSame(7, $firstPage->totalCount);
        self::assertSame(4, $firstPage->totalPages());
        self::assertSame(7, $otherSortPage->totalCount);
        self::assertSame(1, $countQueries);
    }

    private function expenseQuery(Connection $connection): QueryBuilder
    {
        return (new QueryBuilder($connection))
            ->select('e.id', 'e.purchase_date AS cursor_date', 'e.id AS cursor_id')
            ->from('expenses', 'e')
            ->where('e.deleted_at IS NULL OR e.id = :include_deleted')
            ->setParameter('include_deleted', 'test');
    }

    /**
     * @param list<array{0: string, 1: array<array-key, mixed>, 2: array<array-key, mixed>}> $queries
     * @return array{0: string, 1: array<array-key, mixed>, 2: array<array-key, mixed>}
     */
    private static function capturedQuery(array $queries, int $index): array
    {
        if (!array_key_exists($index, $queries)) {
            throw new \LogicException('The expected query was not executed.');
        }

        return $queries[$index];
    }
}

final class RecordingPaginationCursorStore implements PaginationCursorStoreInterface
{
    /** @var array<string, array{scope: string, cursor: KeysetCursor}> */
    private array $cursors = [];

    private int $sequence = 0;

    #[\Override]
    public function store(PaginationScope $scope, KeysetCursor $cursor): string
    {
        $token = 'cursor-' . ++$this->sequence;
        $this->cursors[$token] = [
            'scope' => $scope->cursorFingerprint(),
            'cursor' => $cursor,
        ];

        return $token;
    }

    #[\Override]
    public function load(string $token, PaginationScope $scope): ?KeysetCursor
    {
        $entry = $this->cursors[$token] ?? null;

        return $entry !== null && hash_equals($scope->cursorFingerprint(), $entry['scope'])
            ? $entry['cursor']
            : null;
    }
}
