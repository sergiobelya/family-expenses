<?php

namespace App\Expense\Application\Query;

use App\Core\Domain\ValueObject\UserId;
use App\Expense\Domain\Entity\Expense;

final readonly class ExpenseHistoryMapper
{
    public function toHistoryItem(Expense $expense): ExpenseHistoryItem
    {
        return new ExpenseHistoryItem(
            $expense->getId(),
            $expense->getStore()->getId(),
            $expense->getStore()->getName(),
            $expense->getAmount()->toDecimalString(),
            (string) $expense->getAmount()->getCurrency(),
            $expense->getPurchaseDate(),
            $this->toAllocationViews($expense),
        );
    }

    public function toDetails(Expense $expense, UserId $requestedByUserId): ExpenseDetails
    {
        return new ExpenseDetails(
            $expense->getId(),
            $expense->getStore()->getId(),
            $expense->getStore()->getName(),
            $expense->getAmount()->toDecimalString(),
            (string) $expense->getAmount()->getCurrency(),
            $expense->getPurchaseDate(),
            $expense->getAuthorUserId(),
            $expense->getAuthorUserId()->equals($requestedByUserId),
            $this->toAllocationViews($expense),
        );
    }

    /**
     * @return list<ExpenseAllocationView>
     */
    private function toAllocationViews(Expense $expense): array
    {
        $allocations = [];
        foreach ($expense->getAllocations() as $allocation) {
            $allocations[] = new ExpenseAllocationView(
                $allocation->getCategory()->getId(),
                $allocation->getCategory()->getName(),
                $allocation->getAmount()->toDecimalString(),
            );
        }
        return $allocations;
    }
}
