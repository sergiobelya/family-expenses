<?php

namespace App\Expense\Application\Query;

use App\Core\Application\Pagination\PaginationPage;
use App\Core\Application\Pagination\PaginationRequest;
use App\Expense\Application\ExpenseAuthorizationService;
use App\Expense\Application\Result\ExpenseHistoryItem;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetExpenseHistoryHandler
{
    public function __construct(
        private ExpenseHistoryReadRepositoryInterface $historyReadRepository,
        private ExpenseAuthorizationService $authorization,
        private ExpenseHistoryPageMapper $pageMapper,
    ) {}

    /**
     * @return PaginationPage<ExpenseHistoryItem>
     */
    public function __invoke(GetExpenseHistoryQuery $query): PaginationPage
    {
        $this->authorization->assertMember($query->familyId, $query->requestedByUserId);
        $filters = new ExpenseHistoryFilters();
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
