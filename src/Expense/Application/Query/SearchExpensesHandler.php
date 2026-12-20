<?php

namespace App\Expense\Application\Query;

use App\Core\Application\Pagination\PaginationPage;
use App\Core\Application\Pagination\PaginationRequest;
use App\Expense\Application\ExpenseAuthorizationService;
use App\Expense\Application\Result\ExpenseHistoryItem;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class SearchExpensesHandler
{
    public function __construct(
        private ExpenseHistoryReadRepositoryInterface $historyReadRepository,
        private ExpenseAuthorizationService $authorization,
        private ExpenseHistoryPageMapper $pageMapper,
        private SearchExpensesQueryValidator $queryValidator,
        private ExpenseHistoryFiltersFactory $filtersFactory,
    ) {}

    /**
     * @return PaginationPage<ExpenseHistoryItem>
     */
    public function __invoke(SearchExpensesQuery $query): PaginationPage
    {
        $this->authorization->assertMember($query->familyId, $query->requestedByUserId);
        $this->queryValidator->validate($query);
        $filters = $this->filtersFactory->create($query);
        $page = $this->historyReadRepository->paginate(
            $query->familyId,
            $query->requestedByUserId,
            new PaginationRequest(min(max(1, $query->pageSize), 100), $query->cursorToken),
            $filters,
            $query->includeTotalCount,
        );

        return $this->pageMapper->map($page);
    }
}
