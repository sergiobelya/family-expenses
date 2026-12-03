<?php

namespace App\Expense\Infrastructure\Persistence\Doctrine\Repository;

use App\Core\Application\Pagination\KeysetDefinition;
use App\Core\Application\Pagination\KeysetOrder;
use App\Core\Application\Pagination\PaginationPage;
use App\Core\Application\Pagination\PaginationRequest;
use App\Core\Application\Pagination\PaginationScope;
use App\Core\Application\Pagination\PaginationSortDirection;
use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\UserId;
use App\Core\Infrastructure\Pagination\Doctrine\DoctrineDbalKeysetPaginator;
use App\Expense\Application\Query\ExpenseHistoryFilters;
use App\Expense\Application\Query\ExpenseHistoryReadRepositoryInterface;
use App\Expense\Domain\Entity\Expense;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use UnexpectedValueException;

final readonly class DoctrineExpenseHistoryReadRepository implements ExpenseHistoryReadRepositoryInterface
{
    public function __construct(
        private Connection $connection,
        private EntityManagerInterface $entityManager,
        private DoctrineDbalKeysetPaginator $paginator,
    ) {}

    /**
     * @return PaginationPage<Expense>
     */
    #[\Override]
    public function paginate(
        FamilyId $familyId,
        UserId $requestedByUserId,
        PaginationRequest $request,
        ExpenseHistoryFilters $filters,
        bool $includeTotalCount = false,
    ): PaginationPage {
        $scope = new PaginationScope(
            $familyId,
            $requestedByUserId,
            $filters->fingerprint(),
            ExpenseHistoryFilters::SORT_FINGERPRINT,
        );
        $page = $this->paginator->paginate(
            $this->buildCandidateQuery($filters),
            $this->keysetDefinition(),
            $scope,
            $request,
            $includeTotalCount,
        );

        return new PaginationPage(
            $this->loadExpenses($scope, $page->items),
            $page->pageNumber,
            $page->pageSize,
            $page->hasPrevious,
            $page->hasNext,
            $page->previousCursor,
            $page->nextCursor,
            $page->totalCount,
        );
    }

    /**
     * @return list<CurrencyCode>
     */
    #[\Override]
    public function findCurrenciesByLastPurchase(FamilyId $familyId): array
    {
        $rows = $this->connection->executeQuery(
            <<<'SQL'
                SELECT e.currency
                FROM expenses AS e
                WHERE e.family_id = CAST(:familyId AS UUID)
                  AND e.deleted_at IS NULL
                GROUP BY e.currency
                ORDER BY MAX(e.purchase_date) DESC, e.currency ASC
                SQL,
            ['familyId' => (string) $familyId],
        )->fetchAllAssociative();

        return array_map(static fn(array $row): CurrencyCode => CurrencyCode::fromString((string) $row['currency']), $rows);
    }

    private function buildCandidateQuery(ExpenseHistoryFilters $filters): QueryBuilder
    {
        $query = $this->connection->createQueryBuilder()
            ->select('e.id', 'e.purchase_date AS cursor_purchase_date', 'e.id AS cursor_id')
            ->from('expenses', 'e')
            ->andWhere('e.deleted_at IS NULL');

        $this->applyFilters($query, $filters);

        return $query;
    }

    private function applyFilters(QueryBuilder $query, ExpenseHistoryFilters $filters): void
    {
        if ($filters->storeIds !== []) {
            $query
                ->andWhere('e.store_id IN (:store_ids)')
                ->setParameter(
                    'store_ids',
                    array_map(static fn(StoreId $id): string => $id->toRfc4122(), $filters->storeIds),
                    ArrayParameterType::STRING,
                );
        }
        if ($filters->categoryIds !== []) {
            $query
                ->andWhere('EXISTS (
                    SELECT 1
                    FROM expense_allocations ea
                    WHERE ea.expense_id = e.id
                      AND ea.family_id = e.family_id
                      AND ea.category_id IN (:category_ids)
                )')
                ->setParameter(
                    'category_ids',
                    array_map(static fn(CategoryId $id): string => $id->toRfc4122(), $filters->categoryIds),
                    ArrayParameterType::STRING,
                );
        }
        if ($filters->purchaseDateFrom !== null) {
            $query
                ->andWhere('e.purchase_date >= :purchase_date_from')
                ->setParameter('purchase_date_from', $filters->purchaseDateFrom, Types::DATETIME_IMMUTABLE);
        }
        if ($filters->purchaseDateTo !== null) {
            $query
                ->andWhere('e.purchase_date <= :purchase_date_to')
                ->setParameter('purchase_date_to', $filters->purchaseDateTo, Types::DATETIME_IMMUTABLE);
        }
        if ($filters->currency !== null) {
            $query
                ->andWhere('e.currency = :currency')
                ->setParameter('currency', $filters->currency);
        }
        if ($filters->amountFromMinorUnits !== null) {
            $query
                ->andWhere('CAST(e.amount AS DECIMAL(20,0)) >= :amount_from')
                ->setParameter('amount_from', $filters->amountFromMinorUnits);
        }
        if ($filters->amountToMinorUnits !== null) {
            $query
                ->andWhere('CAST(e.amount AS DECIMAL(20,0)) <= :amount_to')
                ->setParameter('amount_to', $filters->amountToMinorUnits);
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<Expense>
     */
    private function loadExpenses(PaginationScope $scope, array $rows): array
    {
        $expenseIds = $this->expenseIdsFromRows($rows);
        if ($expenseIds === []) {
            return [];
        }

        $expenses = $this->entityManager->createQueryBuilder()
            ->select('e', 'store', 'allocation', 'category')
            ->from(Expense::class, 'e')
            ->leftJoin('e.store', 'store')
            ->leftJoin('e.allocations', 'allocation')
            ->leftJoin('allocation.category', 'category')
            ->where('e.id IN (:expenseIds)')
            ->andWhere('e.familyId = :familyId')
            ->andWhere('e.deletedAt IS NULL')
            ->setParameter('expenseIds', $expenseIds, ArrayParameterType::STRING)
            ->setParameter('familyId', $scope->familyId, 'family_id')
            ->getQuery()
            ->getResult();

        $expensesById = [];
        foreach ($expenses as $expense) {
            if ($expense instanceof Expense) {
                $expensesById[$expense->getId()->toRfc4122()] = $expense;
            }
        }

        $orderedExpenses = [];
        foreach ($expenseIds as $expenseId) {
            if (isset($expensesById[$expenseId])) {
                $orderedExpenses[] = $expensesById[$expenseId];
            }
        }

        return $orderedExpenses;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private function expenseIdsFromRows(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if (!is_string($row['id'] ?? null)) {
                throw new UnexpectedValueException('The paginated expense row has no valid identifier.');
            }

            $ids[] = ExpenseId::fromString($row['id'])->toRfc4122();
        }

        return $ids;
    }

    private function keysetDefinition(): KeysetDefinition
    {
        return new KeysetDefinition('e.family_id', [
            new KeysetOrder('e.purchase_date', 'cursor_purchase_date', PaginationSortDirection::DESC),
            new KeysetOrder('e.id', 'cursor_id', PaginationSortDirection::DESC, true),
        ]);
    }
}
