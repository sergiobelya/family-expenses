<?php

namespace App\Expense\Application\Conversion;

use App\Expense\Application\Draft\ExpenseConversionDraft;
use App\Expense\Application\Draft\ExpenseConversionLookupStatus;
use App\Expense\Application\Draft\ExpenseDraft;

final readonly class ExpenseConversionLookupKeyGenerator
{
    public function forDraft(ExpenseDraft $draft, ExpenseConversionDraft $conversion): string
    {
        if (
            $conversion->lookupStatus === ExpenseConversionLookupStatus::LOOKING_UP
            && $conversion->lookupIdempotencyKey !== null
            && $conversion->draftRevision === $draft->revision
        ) {
            return $conversion->lookupIdempotencyKey;
        }

        return $this->hash([
            $draft->idempotencyKey,
            (string) $draft->revision,
            (string) $conversion->sourceCurrency,
            (string) $conversion->targetCurrency,
            $conversion->purchaseDate->format('Y-m-d'),
            $conversion->requestedProvider ?? 'blended',
            (string) $conversion->requestedTimezone,
            (string) $conversion->lookupAttempt,
        ]);
    }

    public function forEdit(string $operationId, int $revision, ExpenseConversionDraft $conversion): string
    {
        if (
            $conversion->lookupStatus === ExpenseConversionLookupStatus::LOOKING_UP
            && $conversion->lookupIdempotencyKey !== null
        ) {
            return $conversion->lookupIdempotencyKey;
        }

        return $this->hash([
            'expense-edit',
            $operationId,
            (string) $revision,
            (string) $conversion->sourceCurrency,
            (string) $conversion->targetCurrency,
            $conversion->purchaseDate->format('Y-m-d'),
            (string) $conversion->requestedProvider,
            (string) $conversion->requestedTimezone,
            (string) $conversion->lookupAttempt,
        ]);
    }

    /** @param list<string> $parts */
    private function hash(array $parts): string
    {
        return hash('sha256', implode(':', $parts));
    }
}
