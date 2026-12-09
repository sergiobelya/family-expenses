<?php

namespace App\Expense\Application\Command;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\ExpenseConversionSnapshot;
use DateTimeImmutable;

final readonly class PrepareExpenseSaveAttemptCommand
{
    /**
     * @param list<AllocationItem> $allocations
     */
    public function __construct(
        public FamilyId $familyId,
        public UserId $userId,
        public StoreId $storeId,
        public string $amount,
        public string $currency,
        public array $allocations,
        public DateTimeImmutable $purchaseDate,
        public string $idempotencyKey,
        public ?ExpenseConversionSnapshot $conversion = null,
        public bool $saveWithoutConversion = false,
        public ?string $conversionRequestedProvider = null,
    ) {}

    /**
     * @return array{store_id: string, amount: string, currency: string, allocations: list<array{category_id: string, amount: string}>, purchase_date: string, conversion: array<string, mixed>|null, save_without_conversion: bool}
     */
    public function snapshot(): array
    {
        return new AddExpenseCommand(
            $this->familyId,
            $this->userId,
            $this->storeId,
            $this->amount,
            $this->currency,
            $this->allocations,
            $this->purchaseDate,
            $this->idempotencyKey,
            $this->conversion,
            $this->saveWithoutConversion,
            $this->conversionRequestedProvider,
        )->snapshot();
    }
}
