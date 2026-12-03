<?php

namespace App\Expense\Application\Query;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\StoreId;
use DateTimeImmutable;
use JsonException;

final readonly class ExpenseHistoryFilters
{
    public const string SORT_FINGERPRINT = 'purchase_date:desc,expense_id:desc';

    public function __construct(
        public ?StoreId $storeId = null,
        public ?CategoryId $categoryId = null,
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
        return hash('sha256', json_encode([
            'store' => $this->storeId?->toRfc4122(),
            'category' => $this->categoryId?->toRfc4122(),
            'purchase_date_from' => $this->purchaseDateFrom?->format('Y-m-d\TH:i:s.uP'),
            'purchase_date_to' => $this->purchaseDateTo?->format('Y-m-d\TH:i:s.uP'),
            'amount_from_minor_units' => $this->amountFromMinorUnits,
            'amount_to_minor_units' => $this->amountToMinorUnits,
            'currency' => $this->currency,
        ], JSON_THROW_ON_ERROR));
    }

    public function isActive(): bool
    {
        return $this->storeId !== null
            || $this->categoryId !== null
            || $this->purchaseDateFrom !== null
            || $this->purchaseDateTo !== null
            || ($this->amountFromMinorUnits !== null && $this->amountToMinorUnits !== null);
    }

    public function hasAmountRange(): bool
    {
        return $this->amountFromMinorUnits !== null && $this->amountToMinorUnits !== null;
    }

    public function withStoreId(?StoreId $storeId): self
    {
        return clone($this, ['storeId' => $storeId]);
    }

    public function withCategoryId(?CategoryId $categoryId): self
    {
        return clone($this, ['categoryId' => $categoryId]);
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
