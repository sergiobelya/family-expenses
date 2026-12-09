<?php

namespace App\Expense\Application\Command;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\UserId;
use App\Core\Domain\ValueObject\Timezone;
use App\Expense\Application\ExpenseConversionSnapshot;
use DateTimeImmutable;

final readonly class EditExpenseCommand
{
    /**
     * @param AllocationItem[] $allocations
     */
    public function __construct(
        public ExpenseId $expenseId,
        public FamilyId $familyId,
        public UserId $userId,
        public StoreId $storeId,
        public string $amount,
        public string $currency,
        public array $allocations,
        public DateTimeImmutable $purchaseDate,
        public int $expectedVersion,
        public CurrencyCode $reportingCurrency,
        public ?string $expectedProvider,
        public Timezone $expectedTimezone,
        public ?ExpenseConversionSnapshot $conversion = null,
        public bool $saveWithoutConversion = false,
    ) {}
}
