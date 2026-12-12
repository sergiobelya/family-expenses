<?php

namespace App\Expense\Application\Draft;

use App\Core\Domain\ValueObject\CurrencyCode;

final readonly class ExpenseDraftSavePolicy
{
    public function select(
        ExpenseDraft $draft,
        CurrencyCode $reportingCurrency,
        ?bool $saveWithoutConversion,
    ): ?ExpenseDraftSaveDecision {
        if (!$this->hasCompleteDraft($draft)) {
            return null;
        }

        $saveWithoutConversion ??= $draft->saveWithoutConversion;
        if (!$this->requiresConversion($draft, $reportingCurrency)) {
            return new ExpenseDraftSaveDecision(null, null, false);
        }

        return $saveWithoutConversion
            ? $this->withoutConversionDecision($draft, $reportingCurrency)
            : $this->conversionDecision($draft->conversionDraft);
    }

    public function requiresConversion(ExpenseDraft $draft, CurrencyCode $reportingCurrency): bool
    {
        return $draft->currency !== null
            && !$reportingCurrency->equals(CurrencyCode::fromString($draft->currency));
    }

    public function canSaveWithoutConversion(ExpenseDraft $draft, CurrencyCode $reportingCurrency): bool
    {
        return $this->requiresConversion($draft, $reportingCurrency)
            && in_array($draft->conversionDraft?->lookupStatus, [
                ExpenseConversionLookupStatus::UNAVAILABLE,
                ExpenseConversionLookupStatus::TECHNICAL_FAILURE,
            ], true);
    }

    private function withoutConversionDecision(
        ExpenseDraft $draft,
        CurrencyCode $reportingCurrency,
    ): ?ExpenseDraftSaveDecision {
        if (!$this->canSaveWithoutConversion($draft, $reportingCurrency)) {
            return null;
        }

        return new ExpenseDraftSaveDecision(null, $draft->conversionDraft?->requestedProvider, true);
    }

    private function conversionDecision(?ExpenseConversionDraft $conversionDraft): ?ExpenseDraftSaveDecision
    {
        if (
            $conversionDraft === null
            || $conversionDraft->selectedSnapshot() === null
            || $conversionDraft->lookupStatus !== ExpenseConversionLookupStatus::AVAILABLE
        ) {
            return null;
        }

        return new ExpenseDraftSaveDecision($conversionDraft->selectedSnapshot(), $conversionDraft->requestedProvider, false);
    }

    private function hasCompleteDraft(ExpenseDraft $draft): bool
    {
        return $draft->storeId !== null
            && $draft->amount !== null
            && $draft->currency !== null
            && $draft->purchaseDate !== null
            && $draft->categoryAllocations !== [];
    }
}
