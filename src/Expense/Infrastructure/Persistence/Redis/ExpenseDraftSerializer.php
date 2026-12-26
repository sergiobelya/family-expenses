<?php

namespace App\Expense\Infrastructure\Persistence\Redis;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\Draft\ExpenseDraft;
use App\Expense\Application\Draft\ExpenseDraftStatus;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftCategoryState;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftInteractionState;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftStep;
use DateTimeImmutable;
use DateTimeInterface;

final readonly class ExpenseDraftSerializer
{
    /**
     * @return array{draft: array<string, mixed>, interaction: array<string, mixed>|null, draft_revision: int, interaction_revision: int|null}
     */
    public function serialize(
        ExpenseDraft $draft,
        ?ExpenseDraftInteractionState $interaction,
        int $draftRevision,
        ?int $interactionRevision,
    ): array {
        return [
            'draft' => $this->serializeDraft($draft),
            'interaction' => $interaction === null ? null : $this->serializeInteraction($interaction),
            'draft_revision' => $draftRevision,
            'interaction_revision' => $interactionRevision,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function deserializeDraft(array $payload): ?ExpenseDraft
    {
        $draft = $this->draftPayload($payload);
        if ($draft === null) {
            return null;
        }

        return new ExpenseDraft(
            status: ExpenseDraftStatus::from((string) ($draft['status'] ?? 'active')),
            userId: UserId::fromString((string) ($draft['user_id'] ?? '')),
            familyId: FamilyId::fromString((string) ($draft['family_id'] ?? '')),
            storeId: isset($draft['store_id']) ? StoreId::fromString((string) $draft['store_id']) : null,
            defaultCategoryId: isset($draft['default_category_id'])
                ? CategoryId::fromString((string) $draft['default_category_id'])
                : null,
            amount: isset($draft['amount']) ? (string) $draft['amount'] : null,
            currency: isset($draft['currency']) ? (string) $draft['currency'] : null,
            categoryAllocations: $this->parseAllocations($draft),
            categoryCustomized: (bool) ($draft['category_customized'] ?? false),
            purchaseDate: $this->parseDate($draft['purchase_date'] ?? null),
            idempotencyKey: (string) ($draft['idempotency_key'] ?? ''),
            createdAt: $this->parseRequiredDate($draft['created_at'] ?? '2026-01-01T00:00:00+00:00'),
            updatedAt: $this->parseRequiredDate($draft['updated_at'] ?? '2026-01-01T00:00:00+00:00'),
            expiresAt: $this->parseRequiredDate($draft['expires_at'] ?? '2026-01-01T00:00:00+00:00'),
            persistenceRevision: $this->revision($payload, 'draft_revision'),
            conversionDraft: is_array($draft['conversion'] ?? null)
                ? \App\Expense\Application\Draft\ExpenseConversionDraft::fromArray($draft['conversion'])
                : null,
            revision: is_numeric($draft['revision'] ?? null) ? (int) $draft['revision'] : 0,
            saveWithoutConversion: ($draft['save_without_conversion'] ?? false) === true,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function deserializeInteractionState(array $payload): ?ExpenseDraftInteractionState
    {
        $state = $this->interactionPayload($payload);
        if ($state === null || !isset($state['telegram_user_id'], $state['chat_id'])) {
            return null;
        }

        return new ExpenseDraftInteractionState(
            telegramUserId: (int) $state['telegram_user_id'],
            chatId: (int) $state['chat_id'],
            currentStep: ExpenseDraftStep::tryFrom((string) ($state['current_step'] ?? '')) ?? ExpenseDraftStep::UNKNOWN,
            awaitingInput: isset($state['awaiting_input']) ? (string) $state['awaiting_input'] : null,
            returnStep: isset($state['return_step']) ? (string) $state['return_step'] : null,
            cardMessageId: isset($state['card_message_id']) ? (int) $state['card_message_id'] : null,
            cardRevision: (int) ($state['card_revision'] ?? 0),
            storeSearchQuery: isset($state['store_search_query']) ? (string) $state['store_search_query'] : null,
            currencySearchQuery: isset($state['currency_search_query']) ? (string) $state['currency_search_query'] : null,
            currencyPage: max(0, (int) ($state['currency_page'] ?? 0)),
            categoryFlow: ExpenseDraftCategoryState::fromArray(
                is_array($state['category_flow'] ?? null) ? $state['category_flow'] : [],
            ),
            updatedAt: $this->parseRequiredDate($state['updated_at'] ?? '2026-01-01T00:00:00+00:00'),
            draftUpdatedAt: $this->parseDate($state['draft_updated_at'] ?? $state['updated_at'] ?? null),
            persistenceRevision: $this->revision($payload, 'interaction_revision'),
            cancelPreviousStep: isset($state['cancel_previous_step'])
                ? ExpenseDraftStep::tryFrom((string) $state['cancel_previous_step'])
                : null,
            cancelAwaitingInput: isset($state['cancel_awaiting_input']) ? (string) $state['cancel_awaiting_input'] : null,
            cancelReturnStep: isset($state['cancel_return_step']) ? (string) $state['cancel_return_step'] : null,
            pendingCreatedStoreId: isset($state['pending_created_store_id'])
                ? StoreId::fromString((string) $state['pending_created_store_id'])
                : null,
            pendingCreatedStoreDefaultCategoryId: isset($state['pending_created_store_default_category_id'])
                ? CategoryId::fromString((string) $state['pending_created_store_default_category_id'])
                : null,
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    private function draftPayload(array $payload): ?array
    {
        if (array_key_exists('draft', $payload)) {
            return is_array($payload['draft']) ? $payload['draft'] : null;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    private function interactionPayload(array $payload): ?array
    {
        if (array_key_exists('interaction', $payload)) {
            return is_array($payload['interaction']) ? $payload['interaction'] : null;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function revision(array $payload, string $key): int
    {
        $revision = $payload[$key] ?? 0;

        return is_numeric($revision) ? (int) $revision : 0;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeDraft(ExpenseDraft $draft): array
    {
        return [
            'status' => $draft->status->value,
            'user_id' => $draft->userId->toRfc4122(),
            'family_id' => $draft->familyId->toRfc4122(),
            'store_id' => $draft->storeId?->toRfc4122(),
            'default_category_id' => $draft->defaultCategoryId?->toRfc4122(),
            'amount' => $draft->amount,
            'currency' => $draft->currency,
            'category_allocations' => array_map(
                static fn(ExpenseAllocationData $allocation): array => [
                    'category_id' => $allocation->categoryId->toRfc4122(),
                    'amount' => $allocation->amount,
                ],
                $draft->categoryAllocations,
            ),
            'category_customized' => $draft->categoryCustomized,
            'purchase_date' => $draft->purchaseDate === null ? null : $this->formatDate($draft->purchaseDate),
            'idempotency_key' => $draft->idempotencyKey,
            'created_at' => $this->formatDate($draft->createdAt),
            'updated_at' => $this->formatDate($draft->updatedAt),
            'expires_at' => $this->formatDate($draft->expiresAt),
            'conversion' => $draft->conversionDraft?->toArray(),
            'revision' => $draft->revision,
            'save_without_conversion' => $draft->saveWithoutConversion,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeInteraction(ExpenseDraftInteractionState $state): array
    {
        return [
            'telegram_user_id' => $state->telegramUserId,
            'chat_id' => $state->chatId,
            'current_step' => $state->currentStep->value,
            'awaiting_input' => $state->awaitingInput,
            'return_step' => $state->returnStep,
            'card_message_id' => $state->cardMessageId,
            'card_revision' => $state->cardRevision,
            'store_search_query' => $state->storeSearchQuery,
            'currency_search_query' => $state->currencySearchQuery,
            'currency_page' => $state->currencyPage,
            'category_flow' => $state->categoryFlow->toArray(),
            'updated_at' => $this->formatDate($state->updatedAt),
            'cancel_previous_step' => $state->cancelPreviousStep?->value,
            'cancel_awaiting_input' => $state->cancelAwaitingInput,
            'cancel_return_step' => $state->cancelReturnStep,
            'pending_created_store_id' => $state->pendingCreatedStoreId?->toRfc4122(),
            'pending_created_store_default_category_id' => $state->pendingCreatedStoreDefaultCategoryId?->toRfc4122(),
            'draft_updated_at' => $state->draftUpdatedAt === null ? null : $this->formatDate($state->draftUpdatedAt),
        ];
    }

    private function formatDate(DateTimeInterface $date): string
    {
        return $date->format('Y-m-d\TH:i:s.uP');
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<ExpenseAllocationData>
     */
    private function parseAllocations(array $payload): array
    {
        $raw = $payload['category_allocations'] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        $allocations = [];
        foreach ($raw as $item) {
            if (!is_array($item) || !isset($item['category_id'], $item['amount'])) {
                continue;
            }
            $amount = (string) $item['amount'];
            if (!is_numeric($amount)) {
                continue;
            }
            try {
                /** @var numeric-string $amount */
                $allocations[] = new ExpenseAllocationData(CategoryId::fromString((string) $item['category_id']), $amount);
            } catch (\InvalidArgumentException) {
                continue;
            }
        }

        return $allocations;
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
