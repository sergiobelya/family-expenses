<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\StoreId;
use App\Expense\Application\Query\ExpenseDetails;
use DateTimeImmutable;

final readonly class ExpenseEditSession
{
    /**
     * @param list<ExpenseEditAllocation> $allocations
     */
    public function __construct(
        public string $token,
        public ExpenseId $expenseId,
        public StoreId $storeId,
        public string $storeName,
        public string $amount,
        public string $currency,
        public DateTimeImmutable $purchaseDate,
        public array $allocations,
        public ExpenseEditView $view = ExpenseEditView::EDIT,
        public int $revision = 0,
        public int $page = 0,
        public ?string $searchQuery = null,
        public ?int $allocationIndex = null,
    ) {}

    public static function fromDetails(ExpenseDetails $details): self
    {
        return new self(
            token: bin2hex(random_bytes(12)),
            expenseId: $details->expenseId,
            storeId: $details->storeId,
            storeName: $details->storeName,
            amount: $details->amount,
            currency: $details->currency,
            purchaseDate: $details->purchaseDate,
            allocations: array_map(
                static fn($allocation): ExpenseEditAllocation => new ExpenseEditAllocation(
                    $allocation->categoryId,
                    $allocation->categoryName,
                    $allocation->amount,
                ),
                $details->allocations,
            ),
        );
    }

    public function transition(
        ExpenseEditView $view,
        int $page = 0,
        ?string $searchQuery = null,
        ?int $allocationIndex = null,
    ): self {
        return clone($this, [
            'view' => $view,
            'page' => max(0, $page),
            'searchQuery' => $searchQuery,
            'allocationIndex' => $allocationIndex,
            'revision' => $this->revision + 1,
        ]);
    }

    public function withStore(StoreId $storeId, string $storeName): self
    {
        return clone($this, [
            'storeId' => $storeId,
            'storeName' => $storeName,
            'view' => ExpenseEditView::EDIT,
            'revision' => $this->revision + 1,
        ]);
    }

    public function withAmount(string $amount): self
    {
        return clone($this, [
            'amount' => $amount,
            'view' => ExpenseEditView::EDIT,
            'revision' => $this->revision + 1,
        ]);
    }

    public function withCurrency(string $currency): self
    {
        return clone($this, [
            'currency' => $currency,
            'view' => ExpenseEditView::EDIT,
            'revision' => $this->revision + 1,
        ]);
    }

    public function withPurchaseDate(DateTimeImmutable $purchaseDate): self
    {
        return clone($this, [
            'purchaseDate' => $purchaseDate,
            'view' => ExpenseEditView::EDIT,
            'revision' => $this->revision + 1,
        ]);
    }

    public function withAllocation(int $index, ExpenseEditAllocation $allocation): self
    {
        if (!array_key_exists($index, $this->allocations)) {
            throw new \OutOfBoundsException('The expense allocation index does not exist.');
        }

        $allocations = [];
        foreach ($this->allocations as $currentIndex => $currentAllocation) {
            $allocations[] = $currentIndex === $index ? $allocation : $currentAllocation;
        }

        return clone($this, [
            'allocations' => $allocations,
            'view' => ExpenseEditView::CATEGORIES,
            'revision' => $this->revision + 1,
        ]);
    }

    public function withAddedAllocation(): self
    {
        $allocations = [...$this->allocations, new ExpenseEditAllocation(null, null, null)];
        $index = count($allocations) - 1;

        return clone($this, [
            'allocations' => $allocations,
            'view' => ExpenseEditView::CATEGORY,
            'allocationIndex' => $index,
            'page' => 0,
            'searchQuery' => null,
            'revision' => $this->revision + 1,
        ]);
    }

    public function withoutAllocation(int $index): self
    {
        $allocations = $this->allocations;
        array_splice($allocations, $index, 1);

        return clone($this, [
            'allocations' => $allocations,
            'view' => ExpenseEditView::CATEGORIES,
            'allocationIndex' => null,
            'revision' => $this->revision + 1,
        ]);
    }
}
