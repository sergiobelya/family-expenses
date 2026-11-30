<?php

namespace App\Expense\Application\Draft;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\UserId;
use App\Core\Domain\ValueObject\UuidValueObject;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;
use App\Expense\Domain\Entity\ExpenseSaveAttempt;
use DateTimeImmutable;
use LogicException;

/**
 * Expense data and lifecycle needed to resume the draft workflow.
 *
 * Transport-specific interaction state belongs to the presentation adapter.
 */
final class ExpenseDraft
{
    /**
     * @param list<ExpenseAllocationData> $categoryAllocations
     */
    public function __construct(
        public ExpenseDraftStatus $status,
        public UserId $userId,
        public FamilyId $familyId,
        public ?StoreId $storeId,
        public ?CategoryId $defaultCategoryId,
        public ?string $amount,
        public ?string $currency,
        public array $categoryAllocations,
        public bool $categoryCustomized,
        public ?DateTimeImmutable $purchaseDate,
        public string $idempotencyKey,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public DateTimeImmutable $expiresAt,
        public ?int $persistenceRevision = null,
    ) {
    }

    public static function createNew(
        UserId $userId,
        FamilyId $familyId,
        DateTimeImmutable $now,
        int $ttlSeconds = 86400,
    ): self {
        return new self(
            status: ExpenseDraftStatus::ACTIVE,
            userId: $userId,
            familyId: $familyId,
            storeId: null,
            defaultCategoryId: null,
            amount: null,
            currency: null,
            categoryAllocations: [],
            categoryCustomized: false,
            purchaseDate: null,
            idempotencyKey: bin2hex(random_bytes(16)),
            createdAt: $now,
            updatedAt: $now,
            expiresAt: $now->modify("+{$ttlSeconds} seconds"),
        );
    }

    public static function restoreFromSaveAttempt(ExpenseSaveAttempt $attempt): self
    {
        $snapshot = $attempt->snapshot;
        if (
            !is_string($snapshot['store_id'] ?? null)
            || !is_string($snapshot['amount'] ?? null)
            || !is_string($snapshot['currency'] ?? null)
            || !is_string($snapshot['purchase_date'] ?? null)
            || !is_array($snapshot['allocations'] ?? null)
        ) {
            throw new LogicException('Expense save attempt has no recoverable snapshot.');
        }
        $allocations = [];
        foreach ($snapshot['allocations'] as $allocation) {
            if (!is_array($allocation) || !is_string($allocation['category_id'] ?? null) || !is_string($allocation['amount'] ?? null)) {
                throw new LogicException('Expense save attempt snapshot has invalid category allocations.');
            }
            $allocations[] = new ExpenseAllocationData(
                CategoryId::fromString($allocation['category_id']),
                $allocation['amount'],
            );
        }
        $now = new DateTimeImmutable();

        return new self(
            status: $attempt->isCompleted() ? ExpenseDraftStatus::SAVED : ExpenseDraftStatus::SAVE_UNKNOWN,
            userId: $attempt->userId,
            familyId: $attempt->familyId,
            storeId: StoreId::fromString($snapshot['store_id']),
            defaultCategoryId: null,
            amount: $snapshot['amount'],
            currency: $snapshot['currency'],
            categoryAllocations: $allocations,
            categoryCustomized: true,
            purchaseDate: new DateTimeImmutable($snapshot['purchase_date']),
            idempotencyKey: $attempt->idempotencyKey,
            createdAt: $attempt->createdAt,
            updatedAt: $now,
            expiresAt: $now->modify('+100 years'),
        );
    }

    public function setStatus(ExpenseDraftStatus $status): void
    {
        if ($this->status === $status) {
            return;
        }

        $this->status = $status;
        $this->refreshExpiry();
    }

    public function setStore(StoreId $storeId, ?CategoryId $defaultCategoryId = null): void
    {
        if (
            $this->sameId($this->storeId, $storeId)
            && $this->sameId($this->defaultCategoryId, $defaultCategoryId)
        ) {
            return;
        }

        $this->storeId = $storeId;
        $this->defaultCategoryId = $defaultCategoryId;
        $this->refreshExpiry();
    }

    public function setAmount(string $amount, string $currency): void
    {
        if ($this->amount === $amount && $this->currency === $currency) {
            return;
        }

        $this->amount = $amount;
        $this->currency = $currency;
        $this->refreshExpiry();
    }

    public function setCurrency(string $currency): void
    {
        if ($this->currency === $currency) {
            return;
        }

        $this->currency = $currency;
        $this->refreshExpiry();
    }

    /**
     * @param list<ExpenseAllocationData> $allocations
     */
    public function setCategoryAllocations(array $allocations, bool $customized = true): void
    {
        if ($this->categoryCustomized === $customized && $this->allocationsEqual($allocations)) {
            return;
        }

        $this->categoryAllocations = $allocations;
        $this->categoryCustomized = $customized;
        $this->refreshExpiry();
    }

    public function setPurchaseDate(DateTimeImmutable $date): void
    {
        if ($this->purchaseDate?->format('U.u') === $date->format('U.u')) {
            return;
        }

        $this->purchaseDate = $date;
        $this->refreshExpiry();
    }

    public function refreshExpiry(int $ttlSeconds = 86400, ?DateTimeImmutable $now = null): void
    {
        $this->updatedAt = $now ?? new DateTimeImmutable();
        $this->expiresAt = $this->updatedAt->modify("+{$ttlSeconds} seconds");
    }

    public function isExpired(): bool
    {
        return new DateTimeImmutable() >= $this->expiresAt;
    }

    private function sameId(?UuidValueObject $left, ?UuidValueObject $right): bool
    {
        return $left === null || $right === null
            ? $left === $right
            : $left->equals($right);
    }

    /**
     * @param list<ExpenseAllocationData> $allocations
     */
    private function allocationsEqual(array $allocations): bool
    {
        if (count($this->categoryAllocations) !== count($allocations)) {
            return false;
        }

        foreach ($this->categoryAllocations as $index => $allocation) {
            $other = $allocations[$index] ?? null;
            if ($other === null || !$allocation->categoryId->equals($other->categoryId) || $allocation->amount !== $other->amount) {
                return false;
            }
        }

        return true;
    }
}
