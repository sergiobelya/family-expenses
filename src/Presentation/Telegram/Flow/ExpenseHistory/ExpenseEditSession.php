<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Currency\Domain\ValueObject\ExchangeRateValue;
use App\Expense\Application\Draft\ExpenseConversionDraft;
use App\Expense\Application\ExpenseConversionSnapshot;
use App\Expense\Application\Query\ExpenseDetails;
use App\Expense\Domain\ValueObject\ExpenseConversionRateType;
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
        public int $expenseVersion = 1,
        public ?ExpenseConversionSnapshot $previousConversion = null,
        public ?ExpenseConversionDraft $conversionDraft = null,
        public bool $conversionInvalidated = false,
        public bool $saveWithoutConversion = false,
        public ?string $reportingCurrencySnapshot = null,
        public ?string $providerSnapshot = null,
        public ?Timezone $timezoneSnapshot = null,
    ) {}

    public static function fromDetails(
        ExpenseDetails $details,
        CurrencyCode $reportingCurrency,
        string $provider,
        Timezone $timezone,
    ): self {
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
            expenseVersion: $details->version,
            previousConversion: self::conversionSnapshot($details),
            reportingCurrencySnapshot: (string) $reportingCurrency,
            providerSnapshot: $provider,
            timezoneSnapshot: $timezone,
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
        $changed = $currency !== $this->currency;

        return clone($this, [
            'currency' => $currency,
            'view' => ExpenseEditView::EDIT,
            'conversionDraft' => $changed ? null : $this->conversionDraft,
            'conversionInvalidated' => $this->conversionInvalidated || $changed,
            'saveWithoutConversion' => $changed ? false : $this->saveWithoutConversion,
            'revision' => $this->revision + 1,
        ]);
    }

    public function withPurchaseDate(DateTimeImmutable $purchaseDate): self
    {
        $changed = $purchaseDate->format('Y-m-d') !== $this->purchaseDate->format('Y-m-d');

        return clone($this, [
            'purchaseDate' => $purchaseDate,
            'view' => ExpenseEditView::EDIT,
            'conversionDraft' => $changed ? null : $this->conversionDraft,
            'conversionInvalidated' => $this->conversionInvalidated || $changed,
            'saveWithoutConversion' => $changed ? false : $this->saveWithoutConversion,
            'revision' => $this->revision + 1,
        ]);
    }

    public function withConversionDraft(?ExpenseConversionDraft $conversionDraft): self
    {
        $revision = $this->revision + 1;
        $conversionDraft?->advanceRevision($revision);

        return clone($this, [
            'conversionDraft' => $conversionDraft,
            'revision' => $revision,
            'view' => ExpenseEditView::REVIEW,
            'saveWithoutConversion' => false,
        ]);
    }

    public function withoutConversionChoice(): self
    {
        return clone($this, [
            'conversionDraft' => null,
            'saveWithoutConversion' => false,
        ]);
    }

    public function familySettingsChanged(CurrencyCode $reportingCurrency, string $provider, Timezone $timezone): bool
    {
        return $this->reportingCurrencySnapshot !== (string) $reportingCurrency
            || $this->providerSnapshot !== $provider
            || $this->timezoneSnapshot?->equals($timezone) !== true;
    }

    public function withFamilySettings(CurrencyCode $reportingCurrency, string $provider, Timezone $timezone): self
    {
        $reportingCurrencyChanged = $this->reportingCurrencySnapshot !== (string) $reportingCurrency;

        return clone($this, [
            'reportingCurrencySnapshot' => (string) $reportingCurrency,
            'providerSnapshot' => $provider,
            'timezoneSnapshot' => $timezone,
            'conversionDraft' => $reportingCurrencyChanged ? null : $this->conversionDraft,
            'saveWithoutConversion' => $reportingCurrencyChanged ? false : $this->saveWithoutConversion,
            'revision' => $this->revision + 1,
        ]);
    }

    public function withSaveWithoutConversion(bool $saveWithoutConversion): self
    {
        return clone($this, [
            'saveWithoutConversion' => $saveWithoutConversion,
            'view' => ExpenseEditView::REVIEW,
            'revision' => $this->revision + 1,
        ]);
    }

    private static function conversionSnapshot(ExpenseDetails $details): ?ExpenseConversionSnapshot
    {
        $conversion = $details->conversion;
        if ($conversion === null || ($conversion->rateType === ExpenseConversionRateType::AUTOMATIC && $conversion->requestedProvider === null)) {
            return null;
        }

        return new ExpenseConversionSnapshot(
            sourceCurrency: CurrencyCode::fromString($conversion->sourceCurrency),
            targetCurrency: CurrencyCode::fromString($conversion->targetCurrency),
            rateUsed: ExchangeRateValue::fromString($conversion->rate),
            requestedRateDate: $details->purchaseDate,
            rateDate: $conversion->rateDate,
            exchangeRateId: $conversion->exchangeRateId,
            provider: $conversion->provider,
            requestedProvider: $conversion->requestedProvider,
            providerFallbackUsed: $conversion->providerFallbackUsed,
            rateType: $conversion->rateType,
        );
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
