<?php

namespace App\Expense\Application\Validation;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\ExpenseConversionSnapshot;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;
use DateTimeImmutable;

final readonly class ExpenseInput
{
    /**
     * @param list<ExpenseAllocationData> $allocations
     */
    public function __construct(
        public FamilyId $familyId,
        public UserId $userId,
        public StoreId $storeId,
        public string $amount,
        public string $currency,
        public array $allocations,
        public DateTimeImmutable $purchaseDate,
        public string $expectedReportingCurrency,
        public ?string $expectedProvider,
        public string $expectedTimezone,
        public ?string $idempotencyKey,
        public ?ExpenseConversionSnapshot $conversion,
        public bool $saveWithoutConversion,
        public ?string $conversionRequestedProvider,
        public ?string $commandExecutionIdempotencyKey = null,
    ) {}
}
