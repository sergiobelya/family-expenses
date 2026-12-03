<?php

namespace App\Core\Infrastructure\Pagination\Doctrine;

use App\Core\Application\Pagination\KeysetCursor;
use App\Core\Application\Pagination\KeysetDefinition;
use App\Core\Application\Pagination\KeysetTraversalDirection;
use App\Core\Application\Pagination\PaginationRequest;
use App\Core\Application\Pagination\PaginationScope;
use App\Core\Application\Pagination\PaginationSortDirection;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;

final readonly class DoctrineKeysetQueryBuilder
{
    public function __construct(
        private Connection $connection,
    ) {}

    public function buildPageQuery(
        QueryBuilder $query,
        KeysetDefinition $definition,
        PaginationScope $scope,
        PaginationRequest $request,
        ?KeysetCursor $cursor,
        KeysetTraversalDirection $direction,
    ): QueryBuilder {
        $pageQuery = clone $query;
        $familyParameter = $this->uniqueParameterName($pageQuery, '__page_family');
        $pageQuery
            ->andWhere($this->quoteQualifiedIdentifier($definition->familyColumn) . ' = :' . $familyParameter)
            ->setParameter($familyParameter, $scope->familyId->toRfc4122(), Types::GUID);

        if ($cursor !== null) {
            $this->applyCursorBoundary($pageQuery, $definition, $cursor, $direction);
        }
        $this->applyOrder($pageQuery, $definition, $direction);

        return $pageQuery->setFirstResult(0)->setMaxResults($request->pageSize + 1);
    }

    public function buildCountQuery(
        QueryBuilder $query,
        KeysetDefinition $definition,
        PaginationScope $scope,
    ): QueryBuilder {
        $countQuery = clone $query;
        $familyParameter = $this->uniqueParameterName($countQuery, '__count_family');

        return $countQuery
            ->andWhere($this->quoteQualifiedIdentifier($definition->familyColumn) . ' = :' . $familyParameter)
            ->setParameter($familyParameter, $scope->familyId->toRfc4122(), Types::GUID)
            ->resetOrderBy()
            ->setFirstResult(0)
            ->setMaxResults(null);
    }

    private function applyCursorBoundary(
        QueryBuilder $query,
        KeysetDefinition $definition,
        KeysetCursor $cursor,
        KeysetTraversalDirection $direction,
    ): void {
        $terms = [];
        $equalities = [];
        foreach ($definition->orders as $index => $order) {
            $column = $this->quoteQualifiedIdentifier($order->expression);
            $parameter = $this->uniqueParameterName($query, '__page_cursor_' . $index);
            $comparison = $this->comparison($order->direction, $direction);
            $prefix = $equalities === [] ? '' : implode(' AND ', $equalities) . ' AND ';
            $terms[] = '(' . $prefix . $column . ' ' . $comparison . ' :' . $parameter . ')';
            $query->setParameter($parameter, $cursor->position[$index]);
            $equalities[] = $column . ' = :' . $parameter;
        }

        $query->andWhere('(' . implode(' OR ', $terms) . ')');
    }

    private function applyOrder(
        QueryBuilder $query,
        KeysetDefinition $definition,
        KeysetTraversalDirection $direction,
    ): void {
        $query->resetOrderBy();
        foreach ($definition->orders as $order) {
            $sortDirection = $direction === KeysetTraversalDirection::BACKWARD
                ? $order->direction->reversed()
                : $order->direction;
            $query->addOrderBy($this->quoteQualifiedIdentifier($order->expression), $sortDirection->value);
        }
    }

    private function comparison(
        PaginationSortDirection $sortDirection,
        KeysetTraversalDirection $traversal,
    ): string {
        $isGreater = ($sortDirection === PaginationSortDirection::ASC)
            === ($traversal === KeysetTraversalDirection::FORWARD);

        return $isGreater ? '>' : '<';
    }

    private function uniqueParameterName(QueryBuilder $query, string $baseName): string
    {
        $name = $baseName;
        $suffix = 0;
        while (array_key_exists($name, $query->getParameters())) {
            $name = $baseName . '_' . ++$suffix;
        }

        return $name;
    }

    private function quoteQualifiedIdentifier(string $identifier): string
    {
        $platform = $this->connection->getDatabasePlatform();

        return implode('.', array_map($platform->quoteIdentifier(...), explode('.', $identifier)));
    }
}
