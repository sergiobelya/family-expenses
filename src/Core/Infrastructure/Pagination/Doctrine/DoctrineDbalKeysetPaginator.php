<?php

namespace App\Core\Infrastructure\Pagination\Doctrine;

use App\Core\Application\Pagination\KeysetCursor;
use App\Core\Application\Pagination\KeysetDefinition;
use App\Core\Application\Pagination\KeysetTraversalDirection;
use App\Core\Application\Pagination\PaginationCursorStoreInterface;
use App\Core\Application\Pagination\PaginationPage;
use App\Core\Application\Pagination\PaginationRequest;
use App\Core\Application\Pagination\PaginationScope;
use App\Core\Application\Pagination\StalePaginationCursorException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use UnexpectedValueException;

final readonly class DoctrineDbalKeysetPaginator
{
    private const int COUNT_CACHE_TTL = 60;

    public function __construct(
        private Connection $connection,
        private PaginationCursorStoreInterface $cursorStore,
        private CacheInterface $cache,
        private DoctrineKeysetQueryBuilder $queryBuilder,
    ) {}

    /**
     * The caller supplies a fully filtered query with each ordering value selected under its declared result alias.
     * The adapter adds the family restriction and keyset boundary before execution.
     *
     * @return PaginationPage<array<string, mixed>>
     */
    public function paginate(
        QueryBuilder $query,
        KeysetDefinition $definition,
        PaginationScope $scope,
        PaginationRequest $request,
        bool $includeTotalCount = false,
    ): PaginationPage {
        $cursor = $this->loadCursor($request, $scope, $definition);
        $direction = $cursor === null ? KeysetTraversalDirection::FORWARD : $cursor->direction;
        $pageNumber = $cursor === null ? 1 : $cursor->pageNumber;
        $rows = $this->fetchRows($query, $definition, $scope, $request, $cursor, $direction);

        return $this->buildPage(
            $rows,
            $query,
            $definition,
            $scope,
            $request,
            $direction,
            $pageNumber,
            $includeTotalCount,
        );
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return PaginationPage<array<string, mixed>>
     */
    private function buildPage(
        array $rows,
        QueryBuilder $query,
        KeysetDefinition $definition,
        PaginationScope $scope,
        PaginationRequest $request,
        KeysetTraversalDirection $direction,
        int $pageNumber,
        bool $includeTotalCount,
    ): PaginationPage {
        $hasMore = count($rows) > $request->pageSize;
        $items = array_slice($rows, 0, $request->pageSize);
        $items = $direction === KeysetTraversalDirection::BACKWARD ? array_reverse($items) : $items;

        return $this->createPage(
            $items,
            $query,
            $definition,
            $scope,
            $request,
            $direction,
            $pageNumber,
            $hasMore,
            $includeTotalCount,
        );
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return PaginationPage<array<string, mixed>>
     */
    private function createPage(
        array $items,
        QueryBuilder $query,
        KeysetDefinition $definition,
        PaginationScope $scope,
        PaginationRequest $request,
        KeysetTraversalDirection $direction,
        int $pageNumber,
        bool $hasMore,
        bool $includeTotalCount,
    ): PaginationPage {
        $previousToken = $this->previousToken(
            $items,
            $definition,
            $scope,
            $request,
            $direction,
            $pageNumber,
            $hasMore,
        );
        $nextToken = $this->nextToken(
            $items,
            $definition,
            $scope,
            $request,
            $direction,
            $pageNumber,
            $hasMore,
        );

        return new PaginationPage(
            $items,
            $pageNumber,
            $request->pageSize,
            $previousToken !== null,
            $nextToken !== null,
            $previousToken,
            $nextToken,
            $includeTotalCount ? $this->getTotalCount($query, $definition, $scope) : null,
        );
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private function previousToken(
        array $items,
        KeysetDefinition $definition,
        PaginationScope $scope,
        PaginationRequest $request,
        KeysetTraversalDirection $direction,
        int $pageNumber,
        bool $hasMore,
    ): ?string {
        $hasPrevious = $direction === KeysetTraversalDirection::BACKWARD ? $hasMore : $pageNumber > 1;

        return $this->navigationToken(
            $items,
            $definition,
            $scope,
            $request,
            KeysetTraversalDirection::BACKWARD,
            max(1, $pageNumber - 1),
            $hasPrevious,
            0,
        );
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private function nextToken(
        array $items,
        KeysetDefinition $definition,
        PaginationScope $scope,
        PaginationRequest $request,
        KeysetTraversalDirection $direction,
        int $pageNumber,
        bool $hasMore,
    ): ?string {
        $hasNext = $direction === KeysetTraversalDirection::BACKWARD ? $items !== [] : $hasMore;

        return $this->navigationToken(
            $items,
            $definition,
            $scope,
            $request,
            KeysetTraversalDirection::FORWARD,
            $pageNumber + 1,
            $hasNext,
            $items === [] ? 0 : array_key_last($items),
        );
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private function navigationToken(
        array $items,
        KeysetDefinition $definition,
        PaginationScope $scope,
        PaginationRequest $request,
        KeysetTraversalDirection $direction,
        int $pageNumber,
        bool $hasNavigation,
        int $rowIndex,
    ): ?string {
        if (!$hasNavigation || $items === []) {
            return null;
        }

        return $this->cursorStore->store(
            $scope,
            $this->cursorFromRow($items[$rowIndex], $definition, $direction, $pageNumber, $request),
        );
    }

    private function loadCursor(
        PaginationRequest $request,
        PaginationScope $scope,
        KeysetDefinition $definition,
    ): ?KeysetCursor {
        if ($request->cursorToken === null) {
            return null;
        }

        $cursor = $this->cursorStore->load($request->cursorToken, $scope);
        if ($cursor === null || $cursor->pageSize !== $request->pageSize
            || count($cursor->position) !== count(
                $definition->orders,
            )) {
            throw new StalePaginationCursorException();
        }

        return $cursor;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchRows(
        QueryBuilder $query,
        KeysetDefinition $definition,
        PaginationScope $scope,
        PaginationRequest $request,
        ?KeysetCursor $cursor,
        KeysetTraversalDirection $direction,
    ): array {
        $pageQuery = $this->queryBuilder->buildPageQuery($query, $definition, $scope, $request, $cursor, $direction);

        /** @var list<array<string, mixed>> $rows */
        $rows = $pageQuery->executeQuery()->fetchAllAssociative();

        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function cursorFromRow(
        array $row,
        KeysetDefinition $definition,
        KeysetTraversalDirection $direction,
        int $pageNumber,
        PaginationRequest $request,
    ): KeysetCursor {
        $position = [];
        foreach ($definition->orders as $order) {
            $value = $row[$order->resultAlias] ?? null;
            if (!is_int($value) && !is_float($value) && !is_string($value) && !is_bool($value)) {
                throw new UnexpectedValueException(
                    sprintf(
                        'The keyset value "%s" must be selected as a non-null scalar.',
                        $order->resultAlias,
                    ),
                );
            }
            $position[] = $value;
        }

        /** @var non-empty-list<int|float|string|bool> $position */
        return new KeysetCursor($position, $direction, $pageNumber, $request->pageSize);
    }

    private function getTotalCount(
        QueryBuilder $query,
        KeysetDefinition $definition,
        PaginationScope $scope,
    ): int {
        $cacheKey = 'telegram_pagination_count_' . $scope->countFingerprint();
        $count = $this->cache->get($cacheKey, function (ItemInterface $item) use ($query, $definition, $scope): int {
            $item->expiresAfter(self::COUNT_CACHE_TTL);

            return $this->countRows($query, $definition, $scope);
        });

        if ($count < 0) {
            throw new UnexpectedValueException('The cached pagination count is invalid.');
        }

        return $count;
    }

    private function countRows(QueryBuilder $query, KeysetDefinition $definition, PaginationScope $scope): int
    {
        $countQuery = $this->queryBuilder->buildCountQuery($query, $definition, $scope);

        $value = $this->connection->executeQuery(
            'SELECT COUNT(*) FROM (' . $countQuery->getSQL() . ') AS pagination_count',
            $countQuery->getParameters(),
            $countQuery->getParameterTypes(),
        )->fetchOne();
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new UnexpectedValueException('The pagination count query returned a non-integer value.');
        }

        return (int) $value;
    }

}
