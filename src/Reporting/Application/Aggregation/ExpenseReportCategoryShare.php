<?php

namespace App\Reporting\Application\Aggregation;

use App\Core\Domain\ValueObject\CategoryId;

final readonly class ExpenseReportCategoryShare
{
    /**
     * @param numeric-string $amountMinorUnits
     * @param numeric-string|null $remainder
     */
    public function __construct(
        public ?CategoryId $categoryId,
        public ?string $categoryName,
        public string $amountMinorUnits,
        public ?string $remainder = null,
    ) {}

    /**
     * @param numeric-string $amountMinorUnits
     */
    public function withAmount(string $amountMinorUnits): self
    {
        return new self($this->categoryId, $this->categoryName, $amountMinorUnits, $this->remainder);
    }
}
