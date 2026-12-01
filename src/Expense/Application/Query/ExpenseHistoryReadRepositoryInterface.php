<?php

namespace App\Expense\Application\Query;

use App\Core\Application\Pagination\PaginationPage;
use App\Core\Application\Pagination\PaginationRequest;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Domain\Entity\Expense;

interface ExpenseHistoryReadRepositoryInterface
{
    /**
     * @return PaginationPage<Expense>
     */
    public function paginate(
        FamilyId $familyId,
        UserId $requestedByUserId,
        PaginationRequest $request,
        ExpenseHistoryFilters $filters,
        bool $includeTotalCount = false,
    ): PaginationPage;
}
