<?php

namespace App\Expense\Application\Query;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\StoreId;
use DateTimeImmutable;
use JsonException;

final readonly class ExpenseHistoryFilters
{
    public const string SORT_FINGERPRINT = 'purchase_date:desc,expense_id:desc';

    /**
     * @param list<StoreId> $storeIds
     * @param list<CategoryId> $categoryIds
     */
    public function __construct(
        public array $storeIds = [],
        public array $categoryIds = [],
        public ?DateTimeImmutable $purchaseDateFrom = null,
        public ?DateTimeImmutable $purchaseDateTo = null,
        public ?string $amountFromMinorUnits = null,
        public ?string $amountToMinorUnits = null,
        public ?string $currency = null,
    ) {}

    /**
     * @throws JsonException
     */
    public function fingerprint(): string
    {
        $storeIds = array_map(static fn(StoreId $id): string => $id->toRfc4122(), $this->storeIds);
        $categoryIds = array_map(static fn(CategoryId $id): string => $id->toRfc4122(), $this->categoryIds);
        sort($storeIds, SORT_STRING);
        sort($categoryIds, SORT_STRING);

        return hash('sha256', json_encode([
            'stores' => $storeIds,
            'categories' => $categoryIds,
            'purchase_date_from' => $this->purchaseDateFrom?->format('Y-m-d\TH:i:s.uP'),
            'purchase_date_to' => $this->purchaseDateTo?->format('Y-m-d\TH:i:s.uP'),
            'amount_from_minor_units' => $this->amountFromMinorUnits,
            'amount_to_minor_units' => $this->amountToMinorUnits,
            'currency' => $this->currency,
        ], JSON_THROW_ON_ERROR));
    }

    public function isActive(): bool
    {
        return $this->storeIds !== []
            || $this->categoryIds !== []
            || $this->purchaseDateFrom !== null
            || $this->purchaseDateTo !== null
            || ($this->amountFromMinorUnits !== null && $this->amountToMinorUnits !== null);
    }

    public function hasAmountRange(): bool
    {
        return $this->amountFromMinorUnits !== null && $this->amountToMinorUnits !== null;
    }

    /** @param list<StoreId> $storeIds */
    public function withStoreIds(array $storeIds): self
    {
        return clone($this, ['storeIds' => $storeIds]);
    }

    /** @param list<CategoryId> $categoryIds */
    public function withCategoryIds(array $categoryIds): self
    {
        return clone($this, ['categoryIds' => $categoryIds]);
    }

    public function withPurchaseDateRange(?DateTimeImmutable $from, ?DateTimeImmutable $to): self
    {
        return clone($this, ['purchaseDateFrom' => $from, 'purchaseDateTo' => $to]);
    }

    /**
     * @param numeric-string $fromMinorUnits
     * @param numeric-string $toMinorUnits
     */
    public function withAmountRange(string $fromMinorUnits, string $toMinorUnits, string $currency): self
    {
        return clone($this, [
            'amountFromMinorUnits' => $fromMinorUnits,
            'amountToMinorUnits' => $toMinorUnits,
            'currency' => $currency,
        ]);
    }

    public function withoutAmountRange(): self
    {
        return clone($this, [
            'amountFromMinorUnits' => null,
            'amountToMinorUnits' => null,
            'currency' => null,
        ]);
    }
}
