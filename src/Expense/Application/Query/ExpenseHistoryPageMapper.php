<?php

namespace App\Expense\Application\Query;

use App\Core\Application\Pagination\PaginationPage;
use App\Expense\Application\Result\ExpenseHistoryItem;
use App\Expense\Domain\Entity\Expense;

final readonly class ExpenseHistoryPageMapper
{
    public function __construct(
        private ExpenseHistoryMapper $itemMapper,
    ) {}

    /**
     * @param PaginationPage<Expense> $page
     * @return PaginationPage<ExpenseHistoryItem>
     */
    public function map(PaginationPage $page): PaginationPage
    {
        return new PaginationPage(
            array_map(
                fn(Expense $expense): ExpenseHistoryItem => $this->itemMapper->toHistoryItem($expense),
                $page->items,
            ),
            $page->pageNumber,
            $page->pageSize,
            $page->hasPrevious,
            $page->hasNext,
            $page->previousCursor,
            $page->nextCursor,
            $page->totalCount,
        );
    }
}
