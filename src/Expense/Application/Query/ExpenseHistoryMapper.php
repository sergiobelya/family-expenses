<?php

namespace App\Expense\Application\Query;

use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\Result\ExpenseAllocationView;
use App\Expense\Application\Result\ExpenseConversionView;
use App\Expense\Application\Result\ExpenseDetails;
use App\Expense\Application\Result\ExpenseHistoryItem;
use App\Expense\Domain\Entity\Expense;
use App\Expense\Domain\Entity\ExpenseConversion;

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

    public function toDetails(
        Expense $expense,
        UserId $requestedByUserId,
        ?ExpenseConversion $conversion = null,
    ): ExpenseDetails {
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
            $conversion === null ? null : $this->toConversionView($conversion),
            $expense->getVersion(),
        );
    }

    private function toConversionView(ExpenseConversion $conversion): ExpenseConversionView
    {
        return new ExpenseConversionView(
            sourceCurrency: (string) $conversion->getSourceCurrency(),
            targetCurrency: (string) $conversion->getTargetCurrency(),
            rate: (string) $conversion->getRateUsed(),
            rateDate: $conversion->getRateDate(),
            provider: $conversion->getProvider(),
            requestedProvider: $conversion->getRequestedProvider(),
            providerFallbackUsed: $conversion->isProviderFallbackUsed(),
            rateType: $conversion->getRateType(),
            convertedAmount: $conversion->getConvertedAmount()->toDecimalString(),
            exchangeRateId: $conversion->getExchangeRateId(),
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
