<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Expense\Application\Draft\ExpenseConversionDraft;
use App\Expense\Application\ExpenseConversionSnapshot;
use DateTimeImmutable;
use Throwable;

final readonly class ExpenseEditSessionSerializer
{
    /**
     * @return array<string, mixed>
     */
    public static function serialize(ExpenseEditSession $session): array
    {
        return [
            'token' => $session->token,
            'expense_id' => $session->expenseId->toRfc4122(),
            'store_id' => $session->storeId->toRfc4122(),
            'store_name' => $session->storeName,
            'amount' => $session->amount,
            'currency' => $session->currency,
            'purchase_date' => $session->purchaseDate->format(DATE_ATOM),
            'allocations' => array_map(
                static fn(ExpenseEditAllocation $allocation): array => [
                    'category_id' => $allocation->categoryId?->toRfc4122(),
                    'category_name' => $allocation->categoryName,
                    'amount' => $allocation->amount,
                ],
                $session->allocations,
            ),
            'view' => $session->view->value,
            'revision' => $session->revision,
            'page' => $session->page,
            'search_query' => $session->searchQuery,
            'allocation_index' => $session->allocationIndex,
            'expense_version' => $session->expenseVersion,
            'previous_conversion' => $session->previousConversion?->toArray(),
            'conversion_draft' => $session->conversionDraft?->toArray(),
            'conversion_invalidated' => $session->conversionInvalidated,
            'save_without_conversion' => $session->saveWithoutConversion,
            'reporting_currency_snapshot' => $session->reportingCurrencySnapshot,
            'provider_snapshot' => $session->providerSnapshot,
            'timezone_snapshot' => $session->timezoneSnapshot === null ? null : (string) $session->timezoneSnapshot,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function restore(array $data): ?ExpenseEditSession
    {
        if (!self::hasValidData($data)) {
            return null;
        }

        try {
            $previousConversionData = $data['previous_conversion'] ?? null;
            $conversionDraftData = $data['conversion_draft'] ?? null;
            $allocations = [];
            foreach ($data['allocations'] as $row) {
                $allocations[] = new ExpenseEditAllocation(
                    is_string($row['category_id']) ? CategoryId::fromString($row['category_id']) : null,
                    $row['category_name'],
                    $row['amount'],
                );
            }

            return new ExpenseEditSession(
                token: $data['token'],
                expenseId: ExpenseId::fromString($data['expense_id']),
                storeId: StoreId::fromString($data['store_id']),
                storeName: $data['store_name'],
                amount: $data['amount'],
                currency: $data['currency'],
                purchaseDate: new DateTimeImmutable($data['purchase_date']),
                allocations: $allocations,
                view: ExpenseEditView::from($data['view']),
                revision: $data['revision'],
                page: $data['page'],
                searchQuery: $data['search_query'],
                allocationIndex: $data['allocation_index'],
                expenseVersion: $data['expense_version'] ?? 0,
                previousConversion: $previousConversionData === null
                    ? null
                    : ExpenseConversionSnapshot::fromArray($previousConversionData),
                conversionDraft: $conversionDraftData === null
                    ? null
                    : ExpenseConversionDraft::fromArray($conversionDraftData)
                        ?? throw new \UnexpectedValueException('Invalid expense conversion draft.'),
                conversionInvalidated: $data['conversion_invalidated'] ?? false,
                saveWithoutConversion: $data['save_without_conversion'] ?? false,
                reportingCurrencySnapshot: $data['reporting_currency_snapshot'] ?? null,
                providerSnapshot: $data['provider_snapshot'] ?? null,
                timezoneSnapshot: isset($data['timezone_snapshot'])
                    ? Timezone::fromString($data['timezone_snapshot'])
                    : null,
            );
        } catch (Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $data */
    private static function hasValidData(array $data): bool
    {
        if (
            !is_string($data['token'] ?? null)
            || preg_match('/^[a-f0-9]{24}$/', $data['token']) !== 1
            || !is_string($data['expense_id'] ?? null)
            || !is_string($data['store_id'] ?? null)
            || !is_string($data['store_name'] ?? null)
            || !is_string($data['amount'] ?? null)
            || !is_string($data['currency'] ?? null)
            || !is_string($data['purchase_date'] ?? null)
            || !is_string($data['view'] ?? null)
            || ExpenseEditView::tryFrom($data['view']) === null
            || !is_int($data['revision'] ?? null)
            || $data['revision'] < 0
            || (array_key_exists('expense_version', $data) && (!is_int($data['expense_version']) || $data['expense_version'] < 1))
            || (array_key_exists('conversion_invalidated', $data) && !is_bool($data['conversion_invalidated']))
            || (array_key_exists('save_without_conversion', $data) && !is_bool($data['save_without_conversion']))
            || (array_key_exists('reporting_currency_snapshot', $data)
                && $data['reporting_currency_snapshot'] !== null
                && (!is_string($data['reporting_currency_snapshot']) || !in_array($data['reporting_currency_snapshot'], CurrencyCode::supportedCodes(), true)))
            || (array_key_exists('provider_snapshot', $data) && $data['provider_snapshot'] !== null && !is_string($data['provider_snapshot']))
            || (array_key_exists('timezone_snapshot', $data) && $data['timezone_snapshot'] !== null && !is_string($data['timezone_snapshot']))
            || (($data['previous_conversion'] ?? null) !== null && !is_array($data['previous_conversion']))
            || (($data['conversion_draft'] ?? null) !== null && !is_array($data['conversion_draft']))
            || !is_int($data['page'] ?? null)
            || $data['page'] < 0
            || !array_key_exists('search_query', $data)
            || ($data['search_query'] !== null && !is_string($data['search_query']))
            || !array_key_exists('allocation_index', $data)
            || ($data['allocation_index'] !== null && (!is_int($data['allocation_index']) || $data['allocation_index'] < 0))
            || !is_array($data['allocations'] ?? null)
            || !array_is_list($data['allocations'])
        ) {
            return false;
        }

        foreach ($data['allocations'] as $row) {
            if (
                !is_array($row)
                || !array_key_exists('category_id', $row)
                || ($row['category_id'] !== null && !is_string($row['category_id']))
                || !array_key_exists('category_name', $row)
                || ($row['category_name'] !== null && !is_string($row['category_name']))
                || !array_key_exists('amount', $row)
                || ($row['amount'] !== null && !is_string($row['amount']))
            ) {
                return false;
            }
        }

        if (
            in_array($data['view'], [
                ExpenseEditView::CATEGORY->value,
                ExpenseEditView::CATEGORY_SEARCH->value,
                ExpenseEditView::ALLOCATION_AMOUNT->value,
            ], true)
            && ($data['allocation_index'] === null || !array_key_exists($data['allocation_index'], $data['allocations']))
        ) {
            return false;
        }

        return true;
    }
}
