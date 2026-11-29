<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\CategoryId;

final readonly class ExpenseDraftCategoryState
{
    public function __construct(
        public ?string $searchQuery = null,
        public int $page = 0,
        public ?CategoryId $targetCategoryId = null,
        public ?int $targetRow = null,
        public bool $useRemaining = false,
    ) {
    }

    public function equals(self $other): bool
    {
        return $this->searchQuery === $other->searchQuery
            && $this->page === $other->page
            && $this->targetCategoryId?->toRfc4122() === $other->targetCategoryId?->toRfc4122()
            && $this->targetRow === $other->targetRow
            && $this->useRemaining === $other->useRemaining;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'search_query' => $this->searchQuery,
            'page' => $this->page,
            'target_category_id' => $this->targetCategoryId?->toRfc4122(),
            'target_row' => $this->targetRow,
            'use_remaining' => $this->useRemaining,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        return new self(
            searchQuery: isset($payload['search_query']) ? (string) $payload['search_query'] : null,
            page: max(0, (int) ($payload['page'] ?? 0)),
            targetCategoryId: isset($payload['target_category_id'])
                ? CategoryId::fromString((string) $payload['target_category_id'])
                : null,
            targetRow: isset($payload['target_row']) ? (int) $payload['target_row'] : null,
            useRemaining: (bool) ($payload['use_remaining'] ?? false),
        );
    }
}
