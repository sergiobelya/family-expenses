<?php

namespace App\Expense\Application\Conversion;

use App\Expense\Application\Draft\ExpenseConversionDraft;
use App\Expense\Application\Draft\ExpenseConversionLookupStatus;
use App\Expense\Application\Draft\ExpenseDraft;

final readonly class ExpenseConversionLookupKeyGenerator
{
    public function forDraft(ExpenseDraft $draft, ExpenseConversionDraft $conversion, string $updateIdempotencyKey): string
    {
        if (
            $conversion->lookupStatus === ExpenseConversionLookupStatus::LOOKING_UP
            && $conversion->lookupIdempotencyKey !== null
            && $conversion->draftRevision === $draft->revision
        ) {
            return $conversion->lookupIdempotencyKey;
        }

        return $updateIdempotencyKey;
    }

    public function forEdit(string $updateIdempotencyKey, ExpenseConversionDraft $conversion): string
    {
        if (
            $conversion->lookupStatus === ExpenseConversionLookupStatus::LOOKING_UP
            && $conversion->lookupIdempotencyKey !== null
        ) {
            return $conversion->lookupIdempotencyKey;
        }

        return $updateIdempotencyKey;
    }
}
