<?php

namespace App\Expense\Application\Command;

use App\Core\Domain\ValueObject\{
    CurrencyCode,
    FamilyId,
    MoneyAmount,
    StoreId
};
use App\Expense\Application\ExpenseAuthorizationService;
use App\Expense\Application\Validation\ExpenseAllocationCountValidator;
use App\Expense\Application\Validation\ExpenseAmountValidator;
use App\Expense\Domain\Entity\{
    Expense,
    ExpenseAllocation,
    ExpenseCategory,
    ExpenseStore
};
use App\Expense\Domain\Exception\{
    CategoryNotFoundException,
    StoreNotFoundException
};
use App\Expense\Domain\Repository\{
    CategoryRepositoryInterface,
    ExpenseRepositoryInterface,
    ExpenseSaveAttemptRepositoryInterface,
    StoreRepositoryInterface
};
use App\Expense\Domain\ValueObject\ExpenseSaveAttemptStatus;
use App\Expense\Domain\Exception\ExpenseSaveAttemptConflictException;
use DateTimeImmutable;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class AddExpenseHandler
{
    public function __construct(
        private ExpenseRepositoryInterface $expenseRepository,
        private StoreRepositoryInterface $storeRepository,
        private CategoryRepositoryInterface $categoryRepository,
        private ExpenseAmountValidator $amountValidator,
        private ExpenseAllocationCountValidator $allocationCountValidator,
        private ExpenseAuthorizationService $authorization,
        private ExpenseSaveAttemptRepositoryInterface $saveAttemptRepository,
    ) {
    }

    public function __invoke(AddExpenseCommand $command): Expense
    {
        $this->authorization->assertMember($command->familyId, $command->userId);
        $attempt = null;
        if ($command->idempotencyKey !== null) {
            $attempt = $this->saveAttemptRepository->findByIdempotencyKeyForUpdate($command->idempotencyKey, $command->familyId);
            if ($attempt !== null && !$attempt->userId->equals($command->userId)) {
                throw new ExpenseSaveAttemptConflictException();
            }
            if ($attempt === null || $attempt->snapshot !== $command->snapshot()) {
                throw new ExpenseSaveAttemptConflictException();
            }
            if ($attempt->status === ExpenseSaveAttemptStatus::COMPLETED) {
                if ($attempt->expenseId === null) {
                    throw new ExpenseSaveAttemptConflictException();
                }
                $expense = $this->expenseRepository->findByIdAndFamily($attempt->expenseId, $command->familyId);
                if ($expense !== null) {
                    return $expense;
                }
                throw new ExpenseSaveAttemptConflictException();
            }
            if (!$attempt->isPending()) {
                throw new ExpenseSaveAttemptConflictException();
            }
        }
        $this->allocationCountValidator->validate(count($command->allocations));

        $currency = CurrencyCode::fromString($command->currency);
        $totalAmount = MoneyAmount::fromDecimalWithValidation($command->amount, $currency);
        $this->amountValidator->validate($totalAmount);

        $store = $this->assertStoreExists($command->familyId, $command->storeId);
        $categories = $this->assertCategoriesExist($command->familyId, $command->allocations);

        $expense = Expense::create(
            familyId: $command->familyId,
            authorUserId: $command->userId,
            store: $store,
            amount: $totalAmount,
            purchaseDate: $command->purchaseDate,
            allocations: $this->buildAllocations($command->allocations, $currency, $categories),
        );

        $this->expenseRepository->save($expense);
        if ($attempt !== null) {
            $attempt->markCompleted($expense->getId(), new DateTimeImmutable());
            $this->saveAttemptRepository->save($attempt);
        }

        return $expense;
    }

    private function assertStoreExists(
        FamilyId $familyId,
        StoreId $storeId
    ): ExpenseStore {
        $store = $this->storeRepository->findById($storeId, $familyId);
        if ($store === null) {
            throw new StoreNotFoundException((string) $storeId);
        }
        return $store;
    }

    /**
     * @param AllocationItem[] $allocations
     * @return ExpenseCategory[]
     */
    private function assertCategoriesExist(
        FamilyId $familyId,
        array $allocations
    ): array {
        $categories = [];
        foreach ($allocations as $item) {
            $category = $this->categoryRepository->findById($item->categoryId, $familyId);
            if ($category === null) {
                throw new CategoryNotFoundException((string) $item->categoryId);
            }
            $categories[(string) $item->categoryId] = $category;
        }
        return $categories;
    }

    /**
     * @param AllocationItem[] $allocations
     * @param ExpenseCategory[] $categories
     * @return ExpenseAllocation[]
     */
    private function buildAllocations(
        array $allocations,
        CurrencyCode $currency,
        array $categories
    ): array {
        $result = [];
        foreach ($allocations as $item) {
            $category = $categories[(string) $item->categoryId];
            $amount = MoneyAmount::fromDecimalWithValidation($item->amount, $currency);
            $this->amountValidator->validate($amount);
            $result[] = new ExpenseAllocation($category, $amount);
        }
        return $result;
    }
}
