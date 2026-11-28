<?php

namespace App\Expense\Infrastructure\Persistence\Redis;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Domain\ExpenseDraft;
use App\Expense\Domain\ExpenseDraftAllocation;
use App\Expense\Domain\ExpenseDraftCategoryState;
use App\Expense\Domain\ExpenseDraftStep;
use App\Expense\Domain\ExpenseDraftStatus;
use DateTimeImmutable;
use DateTimeInterface;

final readonly class ExpenseDraftSerializer
{
    /** @return array<string, mixed> */
    public function serialize(ExpenseDraft $draft): array
    {
        return [
            'status' => $draft->status->value,
            'user_id' => $draft->userId->toRfc4122(),
            'family_id' => $draft->familyId->toRfc4122(),
            'telegram_user_id' => $draft->telegramUserId,
            'chat_id' => $draft->chatId,
            'current_step' => $draft->currentStep->value,
            'awaiting_input' => $draft->awaitingInput,
            'return_step' => $draft->returnStep,
            'card_message_id' => $draft->cardMessageId,
            'card_revision' => $draft->cardRevision,
            'store_id' => $draft->storeId?->toRfc4122(),
            'default_category_id' => $draft->defaultCategoryId?->toRfc4122(),
            'store_search_query' => $draft->storeSearchQuery,
            'amount' => $draft->amount,
            'currency' => $draft->currency,
            'currency_search_query' => $draft->currencySearchQuery,
            'currency_page' => $draft->currencyPage,
            'category_flow' => $draft->categoryFlow->toArray(),
            'category_allocations' => array_map(
                static fn (ExpenseDraftAllocation $allocation): array => $allocation->toArray(),
                $draft->categoryAllocations
            ),
            'category_customized' => $draft->categoryCustomized,
            'purchase_date' => $draft->purchaseDate?->format(DateTimeImmutable::RFC3339),
            'idempotency_key' => $draft->idempotencyKey,
            'created_at' => $draft->createdAt->format(DateTimeImmutable::RFC3339),
            'updated_at' => $draft->updatedAt->format(DateTimeImmutable::RFC3339),
            'expires_at' => $draft->expiresAt->format(DateTimeImmutable::RFC3339),
        ];
    }

    /** @param array<string, mixed> $payload */
    public function deserialize(array $payload): ExpenseDraft
    {
        return new ExpenseDraft(...$this->draftAttributes($payload));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{
     *     status: ExpenseDraftStatus,
     *     userId: UserId,
     *     familyId: FamilyId,
     *     telegramUserId: int,
     *     chatId: int,
     *     currentStep: ExpenseDraftStep,
     *     awaitingInput: ?string,
     *     returnStep: ?string,
     *     cardMessageId: ?int,
     *     cardRevision: int,
     *     storeId: ?StoreId,
     *     defaultCategoryId: ?CategoryId,
     *     storeSearchQuery: ?string,
     *     amount: ?string,
     *     currency: ?string,
     *     categoryAllocations: list<ExpenseDraftAllocation>,
     *     categoryCustomized: bool,
     *     purchaseDate: ?DateTimeImmutable,
     *     idempotencyKey: string,
     *     createdAt: DateTimeImmutable,
     *     updatedAt: DateTimeImmutable,
     *     expiresAt: DateTimeImmutable,
     *     currencySearchQuery: ?string,
     *     currencyPage: int,
     *     categoryFlow: ExpenseDraftCategoryState
     * }
     */
    private function draftAttributes(array $payload): array
    {
        return array_merge(
            $this->identityAttributes($payload),
            $this->expenseAttributes($payload),
            $this->lifecycleAttributes($payload)
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status: ExpenseDraftStatus, userId: UserId, familyId: FamilyId, telegramUserId: int, chatId: int, currentStep: ExpenseDraftStep, awaitingInput: ?string, returnStep: ?string, cardMessageId: ?int, cardRevision: int}
     */
    private function identityAttributes(array $payload): array
    {
        return [
            'status' => ExpenseDraftStatus::from((string) ($payload['status'] ?? 'active')),
            'userId' => UserId::fromString((string) ($payload['user_id'] ?? '')),
            'familyId' => FamilyId::fromString((string) ($payload['family_id'] ?? '')),
            'telegramUserId' => (int) ($payload['telegram_user_id'] ?? 0),
            'chatId' => (int) ($payload['chat_id'] ?? 0),
            'currentStep' => ExpenseDraftStep::tryFrom((string) ($payload['current_step'] ?? '')) ?? ExpenseDraftStep::UNKNOWN,
            'awaitingInput' => $payload['awaiting_input'] ?? null,
            'returnStep' => $payload['return_step'] ?? null,
            'cardMessageId' => $payload['card_message_id'] ?? null,
            'cardRevision' => (int) ($payload['card_revision'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{storeId: ?StoreId, defaultCategoryId: ?CategoryId, storeSearchQuery: ?string, amount: ?string, currency: ?string, categoryAllocations: list<ExpenseDraftAllocation>, categoryCustomized: bool, currencySearchQuery: ?string, currencyPage: int, categoryFlow: ExpenseDraftCategoryState}
     */
    private function expenseAttributes(array $payload): array
    {
        return [
            'storeId' => isset($payload['store_id']) ? StoreId::fromString((string) $payload['store_id']) : null,
            'defaultCategoryId' => isset($payload['default_category_id'])
                ? CategoryId::fromString((string) $payload['default_category_id'])
                : null,
            'storeSearchQuery' => isset($payload['store_search_query']) ? (string) $payload['store_search_query'] : null,
            'amount' => $payload['amount'] ?? null,
            'currency' => $payload['currency'] ?? null,
            'categoryAllocations' => $this->parseAllocations($payload),
            'categoryCustomized' => (bool) ($payload['category_customized'] ?? false),
            'currencySearchQuery' => isset($payload['currency_search_query'])
                ? (string) $payload['currency_search_query']
                : null,
            'currencyPage' => max(0, (int) ($payload['currency_page'] ?? 0)),
            'categoryFlow' => ExpenseDraftCategoryState::fromArray(
                is_array($payload['category_flow'] ?? null) ? $payload['category_flow'] : []
            ),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{purchaseDate: ?DateTimeImmutable, idempotencyKey: string, createdAt: DateTimeImmutable, updatedAt: DateTimeImmutable, expiresAt: DateTimeImmutable}
     */
    private function lifecycleAttributes(array $payload): array
    {
        return [
            'purchaseDate' => $this->parseDate($payload['purchase_date'] ?? null),
            'idempotencyKey' => (string) ($payload['idempotency_key'] ?? ''),
            'createdAt' => $this->parseRequiredDate($payload['created_at'] ?? '2026-01-01T00:00:00+00:00'),
            'updatedAt' => $this->parseRequiredDate($payload['updated_at'] ?? '2026-01-01T00:00:00+00:00'),
            'expiresAt' => $this->parseRequiredDate($payload['expires_at'] ?? '2026-01-01T00:00:00+00:00'),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<ExpenseDraftAllocation>
     */
    private function parseAllocations(array $payload): array
    {
        $raw = $payload['category_allocations'] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        $allocations = [];
        foreach ($raw as $item) {
            $allocation = $this->parseAllocation($item);
            if ($allocation !== null) {
                $allocations[] = $allocation;
            }
        }

        return $allocations;
    }

    private function parseAllocation(mixed $item): ?ExpenseDraftAllocation
    {
        if (!is_array($item) || !isset($item['category_id'], $item['amount'])) {
            return null;
        }
        $amount = (string) $item['amount'];
        if (!is_numeric($amount)) {
            return null;
        }

        try {
            /** @var numeric-string $amount */
            return new ExpenseDraftAllocation(CategoryId::fromString((string) $item['category_id']), $amount);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function parseDate(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat(DateTimeInterface::RFC3339, $value);

        return $date ?: new DateTimeImmutable($value);
    }

    private function parseRequiredDate(mixed $value): DateTimeImmutable
    {
        $date = is_string($value) ? DateTimeImmutable::createFromFormat(DateTimeInterface::RFC3339, $value) : false;

        return $date ?: new DateTimeImmutable((string) $value);
    }
}
