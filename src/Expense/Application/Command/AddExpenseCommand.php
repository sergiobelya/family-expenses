<?php

namespace App\Expense\Application\Command;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\ExpenseConversionSnapshot;
use DateTimeImmutable;

final readonly class AddExpenseCommand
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
        public ?string $idempotencyKey = null,
        public ?ExpenseConversionSnapshot $conversion = null,
        public bool $saveWithoutConversion = false,
        public ?string $conversionRequestedProvider = null,
        public ?string $commandExecutionIdempotencyKey = null,
    ) {}

    /**
     * @return array{
     *     store_id: string,
     *     amount: string,
     *     currency: string,
     *     allocations: list<array{category_id: string, amount: string}>,
     *     purchase_date: string,
     *     conversion: array<string, mixed>|null,
     *     save_without_conversion: bool
     * }
     */
    public function snapshot(): array
    {
        $allocations = [];
        foreach ($this->allocations as $allocation) {
            $allocations[] = [
                'category_id' => $allocation->categoryId->toRfc4122(),
                'amount' => $allocation->amount,
            ];
        }

        return [
            'store_id' => $this->storeId->toRfc4122(),
            'amount' => $this->amount,
            'currency' => $this->currency,
            'allocations' => $allocations,
            'purchase_date' => $this->purchaseDate->format('Y-m-d'),
            'conversion' => $this->conversion === null
                ? null
                : [
                    'snapshot' => $this->conversion->toArray(),
                    'requested_provider' => $this->conversionRequestedProvider,
                ],
            'save_without_conversion' => $this->saveWithoutConversion,
        ];
    }
}
