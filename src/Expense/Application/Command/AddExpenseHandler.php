<?php

namespace App\Expense\Application\Command;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStartResult;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\ExpenseAuthorizationService;
use App\Expense\Application\Conversion\ExpenseConversionCalculator;
use App\Expense\Application\ExpenseConversionSnapshot;
use App\Expense\Application\Validation\ExpenseAllocationCountValidator;
use App\Expense\Application\Validation\ExpenseAmountValidator;
use App\Expense\Domain\Entity\{
    Expense,
    ExpenseAllocation,
    ExpenseCategory,
    ExpenseConversion,
    ExpenseSaveAttempt,
    ExpenseStore,
};
use App\Expense\Domain\Exception\{
    CategoryNotFoundException,
    ExpenseConversionValidationError,
    ExpenseSaveAttemptConflictException,
    InvalidExpenseConversionException,
    StoreNotFoundException
};
use App\Expense\Domain\Repository\{
    CategoryRepositoryInterface,
    ExpenseRepositoryInterface,
    ExpenseConversionRepositoryInterface,
    ExpenseSaveAttemptRepositoryInterface,
    StoreRepositoryInterface
};
use App\Expense\Domain\ValueObject\ExpenseSaveAttemptStatus;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Expense\Application\Family\ExpenseFamilyWriteSettings;
use App\Expense\Application\Family\ExpenseFamilyWriteSettingsProviderInterface;
use DateTimeImmutable;
use LogicException;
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
        private ExpenseConversionRepositoryInterface $conversionRepository,
        private ExpenseFamilyWriteSettingsProviderInterface $familyWriteSettingsProvider,
        private ExpenseConversionCalculator $conversionCalculator,
        private CommandExecutionStoreInterface $executions,
    ) {}

    public function __invoke(AddExpenseCommand $command): Expense
    {
        $this->authorization->assertMember($command->familyId, $command->userId);
        $executionStart = $this->startExecution($command);
        $familySettings = $this->familyWriteSettings($command->familyId, $command->userId);
        if ($executionStart !== null && !$executionStart->created) {
            return $this->expenseFromExecution($executionStart->execution, $command);
        }

        $expense = $this->saveExpense($command, $familySettings);
        if ($command->commandExecutionIdempotencyKey !== null) {
            $this->executions->succeed($command->commandExecutionIdempotencyKey, [
                'expense_id' => (string) $expense->getId(),
            ]);
        }

        return $expense;
    }

    private function saveExpense(AddExpenseCommand $command, ExpenseFamilyWriteSettings $familySettings): Expense
    {
        $attempt = $this->findSaveAttempt($command);
        if ($attempt instanceof Expense) {
            return $attempt;
        }
        $this->allocationCountValidator->validate(count($command->allocations));

        $this->assertFamilySettingsUnchanged($command, $familySettings);
        $currency = CurrencyCode::fromString($command->currency);
        $reportingCurrency = $familySettings->reportingCurrency;
        $this->validateConversionSelection($command, $currency, $reportingCurrency);
        $totalAmount = MoneyAmount::fromDecimalWithValidation($command->amount, $currency);
        $this->amountValidator->validate($totalAmount);

        $expense = $this->createExpense($command, $currency, $totalAmount);
        if ($attempt !== null) {
            $attempt->markCompleted($expense->getId(), new DateTimeImmutable());
            $this->saveAttemptRepository->save($attempt);
        }

        return $expense;
    }

    private function findSaveAttempt(AddExpenseCommand $command): Expense|ExpenseSaveAttempt|null
    {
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

        return $attempt;
    }

    private function familyWriteSettings(FamilyId $familyId, UserId $userId): ExpenseFamilyWriteSettings
    {
        $settings = $this->familyWriteSettingsProvider->findForUser($familyId, $userId);
        if ($settings === null) {
            throw NotFamilyMemberException::forFamily((string) $familyId, (string) $userId);
        }

        return $settings;
    }

    private function assertFamilySettingsUnchanged(
        AddExpenseCommand $command,
        ExpenseFamilyWriteSettings $settings,
    ): void {
        if (
            $settings->defaultExchangeRateProvider !== $command->expectedProvider
            || (string) $settings->timezone !== $command->expectedTimezone
        ) {
            throw new InvalidExpenseConversionException(ExpenseConversionValidationError::FAMILY_SETTINGS_CHANGED);
        }
        if ((string) $settings->reportingCurrency !== $command->expectedReportingCurrency) {
            throw new InvalidExpenseConversionException(ExpenseConversionValidationError::REPORTING_CURRENCY_CHANGED);
        }
    }

    private function createExpense(
        AddExpenseCommand $command,
        CurrencyCode $currency,
        MoneyAmount $totalAmount,
    ): Expense {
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
        if ($command->conversion !== null) {
            $this->saveConversion($command, $expense, $currency, $command->conversion);
        }

        return $expense;
    }

    private function startExecution(AddExpenseCommand $command): ?CommandExecutionStartResult
    {
        if ($command->commandExecutionIdempotencyKey === null) {
            return null;
        }

        return $this->executions->start(
            $command->commandExecutionIdempotencyKey,
            'expense.add',
            [
                'family_id' => (string) $command->familyId,
                'requested_by_user_id' => (string) $command->userId,
                'save_attempt_idempotency_key' => $command->idempotencyKey,
                'expense' => $command->snapshot(),
            ],
        );
    }

    private function expenseFromExecution(CommandExecution $execution, AddExpenseCommand $command): Expense
    {
        $expenseId = $execution->outcomePayload['expense_id'] ?? null;
        if ($execution->status !== CommandExecutionStatus::SUCCEEDED || !is_string($expenseId)) {
            throw new ExpenseSaveAttemptConflictException();
        }

        return $this->expenseRepository->findByIdAndFamily(
            ExpenseId::fromString($expenseId),
            $command->familyId,
        ) ?? throw new LogicException('A completed expense creation has no saved expense.');
    }

    private function validateConversionSelection(
        AddExpenseCommand $command,
        CurrencyCode $sourceCurrency,
        CurrencyCode $reportingCurrency,
    ): void {
        $sameCurrency = $sourceCurrency->equals($reportingCurrency);
        if ($command->conversion !== null) {
            if (
                $sameCurrency
                || !$command->conversion->sourceCurrency->equals($sourceCurrency)
                || !$command->conversion->targetCurrency->equals($reportingCurrency)
                || $command->conversion->requestedRateDate->format('Y-m-d') !== $command->purchaseDate->format('Y-m-d')
            ) {
                throw new InvalidExpenseConversionException(
                    ExpenseConversionValidationError::REPORTING_CURRENCY_CHANGED,
                );
            }
            return;
        }

        if (!$sameCurrency && !$command->saveWithoutConversion) {
            throw new InvalidExpenseConversionException(ExpenseConversionValidationError::RATE_REQUIRED);
        }
    }

    private function saveConversion(
        AddExpenseCommand $command,
        Expense $expense,
        CurrencyCode $sourceCurrency,
        ExpenseConversionSnapshot $snapshot,
    ): void {
        $convertedAmount = $this->conversionCalculator->convert($command->amount, $sourceCurrency, $snapshot);
        $conversion = ExpenseConversion::create(
            familyId: $command->familyId,
            expenseId: $expense->getId(),
            sourceCurrency: $snapshot->sourceCurrency,
            targetCurrency: $snapshot->targetCurrency,
            exchangeRateId: $snapshot->exchangeRateId,
            rateUsed: $snapshot->rateUsed,
            rateDate: $snapshot->rateDate,
            provider: $snapshot->provider,
            requestedProvider: $snapshot->requestedProvider,
            providerFallbackUsed: $snapshot->providerFallbackUsed,
            rateType: $snapshot->rateType,
            convertedAmount: $convertedAmount,
            calculatedAt: new DateTimeImmutable('now', new \DateTimeZone('UTC')),
        );
        $this->conversionRepository->saveNewVersion($conversion);
    }

    private function assertStoreExists(
        FamilyId $familyId,
        StoreId $storeId,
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
        array $allocations,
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
        array $categories,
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
