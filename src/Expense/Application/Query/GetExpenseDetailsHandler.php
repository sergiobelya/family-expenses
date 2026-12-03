<?php

namespace App\Expense\Application\Query;

use App\Expense\Application\ExpenseAuthorizationService;
use App\Expense\Domain\Entity\Expense;
use App\Expense\Domain\Exception\ExpenseNotFoundException;
use App\Expense\Domain\Repository\ExpenseRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetExpenseDetailsHandler
{
    public function __construct(
        private ExpenseRepositoryInterface $expenseRepository,
        private ExpenseAuthorizationService $authorization,
        private ExpenseHistoryMapper $mapper,
    ) {}

    public function __invoke(GetExpenseDetailsQuery $query): ExpenseDetails
    {
        $this->authorization->assertMember($query->familyId, $query->requestedByUserId);
        $expense = $this->expenseRepository->findByIdAndFamily($query->expenseId, $query->familyId);
        if ($expense === null) {
            throw new ExpenseNotFoundException((string) $query->expenseId);
        }

        return $this->mapper->toDetails($expense, $query->requestedByUserId);
    }
}
