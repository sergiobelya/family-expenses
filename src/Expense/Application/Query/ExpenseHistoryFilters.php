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
}
