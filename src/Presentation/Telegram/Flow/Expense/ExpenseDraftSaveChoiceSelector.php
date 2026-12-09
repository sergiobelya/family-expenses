<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Expense\Application\Draft\ExpenseConversionLookupStatus;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;

final readonly class ExpenseDraftSaveChoiceSelector
{
    public function select(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        ?bool $saveWithoutConversion,
    ): ?ExpenseDraftSaveChoice {
        $draft = $session->draft;
        if (!$this->hasCompleteDraft($session) || $draft->currency === null) {
            return null;
        }
        $saveWithoutConversion ??= $draft->saveWithoutConversion;
        $needsConversion = !$context->activeFamily->getReportingCurrency()->equals(CurrencyCode::fromString($draft->currency));
        if (!$needsConversion) {
            return new ExpenseDraftSaveChoice(null, null, false);
        }

        return $this->conversionChoice($session, $saveWithoutConversion);
    }

    private function conversionChoice(ExpenseDraftSession $session, bool $saveWithoutConversion): ?ExpenseDraftSaveChoice
    {
        $conversionDraft = $session->draft->conversionDraft;
        if ($saveWithoutConversion) {
            if (!$this->canSkipConversion($conversionDraft?->lookupStatus)) {
                return null;
            }
            return new ExpenseDraftSaveChoice(null, $conversionDraft?->requestedProvider, true);
        }

        if ($conversionDraft === null) {
            return null;
        }
        $conversion = $conversionDraft->selectedSnapshot();
        if ($conversion === null || $conversionDraft->lookupStatus !== ExpenseConversionLookupStatus::AVAILABLE) {
            return null;
        }

        return new ExpenseDraftSaveChoice($conversion, $conversionDraft->requestedProvider, false);
    }

    private function hasCompleteDraft(ExpenseDraftSession $session): bool
    {
        $draft = $session->draft;
        return $draft->storeId !== null
            && $draft->amount !== null
            && $draft->currency !== null
            && $draft->purchaseDate !== null
            && $draft->categoryAllocations !== [];
    }

    private function canSkipConversion(?ExpenseConversionLookupStatus $status): bool
    {
        return in_array(
            $status,
            [ExpenseConversionLookupStatus::UNAVAILABLE, ExpenseConversionLookupStatus::TECHNICAL_FAILURE],
            true,
        );
    }
}
