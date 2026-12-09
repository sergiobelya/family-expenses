<?php

namespace App\Expense\Application\Command;

use App\Core\Domain\ValueObject\{
    CurrencyCode,
    FamilyId,
    MoneyAmount,
    StoreId,
    UserId
};
use App\Core\Domain\ValueObject\ExpenseId;
use App\Expense\Application\ExpenseAuthorizationService;
use App\Expense\Application\Conversion\ExpenseConversionCalculator;
use App\Expense\Application\Validation\ExpenseAllocationCountValidator;
use App\Expense\Application\Validation\ExpenseAmountValidator;
use App\Expense\Domain\Entity\{
    Expense,
    ExpenseAllocation,
    ExpenseCategory,
    ExpenseConversion,
    ExpenseStore
};
use App\Expense\Domain\Exception\{
    CategoryNotFoundException,
    ExpenseRevisionConflictException,
    ExpenseNotFoundException,
    ExpenseConversionValidationError,
    InvalidExpenseConversionException,
    StoreNotFoundException
};
use App\Expense\Domain\Repository\{
    CategoryRepositoryInterface,
    ExpenseConversionRepositoryInterface,
    ExpenseRepositoryInterface,
    StoreRepositoryInterface
};
use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use App\Family\Domain\Exception\FamilyNotFoundException;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class EditExpenseHandler
{
    public function __construct(
        private ExpenseRepositoryInterface $expenseRepository,
        private StoreRepositoryInterface $storeRepository,
        private CategoryRepositoryInterface $categoryRepository,
        private ExpenseAllocationCountValidator $allocationCountValidator,
        private ExpenseAmountValidator $amountValidator,
        private ExpenseAuthorizationService $authorization,
        private ExpenseConversionRepositoryInterface $conversionRepository,
        private FamilyRepositoryInterface $familyRepository,
        private ExpenseConversionCalculator $conversionCalculator,
    ) {}

    public function __invoke(EditExpenseCommand $command): Expense
    {
        $this->authorization->assertMember($command->familyId, $command->userId);

        $expense = $this->assertExpenseExists($command->expenseId, $command->familyId);
        $this->authorization->assertAuthor($expense, $command->userId);
        if ($expense->getVersion() !== $command->expectedVersion) {
            throw new ExpenseRevisionConflictException();
        }
        $this->allocationCountValidator->validate(count($command->allocations));

        $currency = $this->assertCurrencyCode($command->currency);
        $settings = $this->familyRepository->findExpenseWriteSettings($command->familyId)
            ?? throw FamilyNotFoundException::withId((string) $command->familyId);
        $expectedProvider = $command->expectedProvider === null
            ? null
            : ExchangeRateProvider::tryFromString($command->expectedProvider);
        $providerMatches = $command->expectedProvider === null
            ? $settings->exchangeRateProvider === null
            : $expectedProvider !== null && $settings->exchangeRateProvider?->id === $expectedProvider->id;
        if (
            !$settings->reportingCurrency->equals($command->reportingCurrency)
            || !$providerMatches
            || !$settings->timezone->equals($command->expectedTimezone)
        ) {
            throw new InvalidExpenseConversionException(ExpenseConversionValidationError::FAMILY_SETTINGS_CHANGED);
        }
        $reportingCurrency = $settings->reportingCurrency;
        $this->validateConversionSelection($command, $currency, $reportingCurrency);
        /** @var numeric-string $totalAmountStr */
        $totalAmountStr = $command->amount;
        $totalAmount = MoneyAmount::fromDecimalWithValidation($totalAmountStr, $currency);
        $this->amountValidator->validate($totalAmount);

        $store = $this->assertStoreExists($command->familyId, $command->storeId);
        $categories = $this->assertCategoriesExist($command->familyId, $command->allocations);

        $expense->edit(
            store: $store,
            amount: $totalAmount,
            purchaseDate: $command->purchaseDate,
            allocations: $this->buildAllocations($command->allocations, $currency, $categories),
            actorUserId: $command->userId,
        );

        $this->expenseRepository->save($expense);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->conversionRepository->supersedeAllActiveForExpense($command->familyId, $command->expenseId, $now);
        $this->persistConversion($command, $expense, $currency, $reportingCurrency, $now);

        return $expense;
    }

    private function validateConversionSelection(
        EditExpenseCommand $command,
        CurrencyCode $currency,
        CurrencyCode $reportingCurrency,
    ): void {
        if ($currency->equals($reportingCurrency)) {
            if ($command->conversion !== null || $command->saveWithoutConversion) {
                throw new InvalidExpenseConversionException(ExpenseConversionValidationError::INVALID_RATE_PROVENANCE);
            }

            return;
        }

        $snapshot = $command->conversion;
        if ($snapshot === null) {
            if (!$command->saveWithoutConversion) {
                throw new InvalidExpenseConversionException(ExpenseConversionValidationError::RATE_REQUIRED);
            }

            return;
        }

        if (
            $command->saveWithoutConversion
            || !$snapshot->sourceCurrency->equals($currency)
            || !$snapshot->targetCurrency->equals($reportingCurrency)
            || $snapshot->requestedRateDate->format('Y-m-d') !== $command->purchaseDate->format('Y-m-d')
            || ($snapshot->rateType === \App\Expense\Domain\ValueObject\ExpenseConversionRateType::MANUAL
                && $snapshot->rateDate->format('Y-m-d') !== $command->purchaseDate->format('Y-m-d'))
        ) {
            throw new InvalidExpenseConversionException(ExpenseConversionValidationError::INVALID_RATE_PROVENANCE);
        }
    }

    private function persistConversion(
        EditExpenseCommand $command,
        Expense $expense,
        CurrencyCode $currency,
        CurrencyCode $reportingCurrency,
        DateTimeImmutable $now,
    ): void {
        $snapshot = $command->conversion;
        if ($snapshot === null) {
            return;
        }

        $convertedAmount = $this->conversionCalculator->convert($command->amount, $currency, $snapshot);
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
            calculatedAt: $now,
        );
        $this->conversionRepository->saveNewVersion($conversion);
    }

    private function assertExpenseExists(ExpenseId $expenseId, FamilyId $familyId): Expense
    {
        $expense = $this->expenseRepository->findByIdAndFamily($expenseId, $familyId);
        if ($expense === null) {
            throw new ExpenseNotFoundException((string) $expenseId);
        }
        return $expense;
    }

    private function assertCurrencyCode(string $currency): CurrencyCode
    {
        return CurrencyCode::fromString($currency);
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
            /** @var numeric-string $itemAmount */
            $itemAmount = $item->amount;
            $amount = MoneyAmount::fromDecimalWithValidation($itemAmount, $currency);
            $this->amountValidator->validate($amount);
            $result[] = new ExpenseAllocation($category, $amount);
        }
        return $result;
    }
}
