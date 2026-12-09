<?php

namespace App\Expense\Domain\Entity;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Currency\Domain\ValueObject\ExchangeRateId;
use App\Currency\Domain\ValueObject\ExchangeRateValue;
use App\Expense\Domain\Exception\ExpenseConversionValidationError;
use App\Expense\Domain\Exception\InvalidExpenseConversionException;
use App\Expense\Domain\ValueObject\ExpenseConversionId;
use App\Expense\Domain\ValueObject\ExpenseConversionRateType;
use DateTimeImmutable;

final class ExpenseConversion
{
    private function __construct(
        private ExpenseConversionId $id,
        private FamilyId $familyId,
        private ExpenseId $expenseId,
        private CurrencyCode $sourceCurrency,
        private CurrencyCode $targetCurrency,
        private ?ExchangeRateId $exchangeRateId,
        private ExchangeRateValue $rateUsed,
        private DateTimeImmutable $rateDate,
        private ?string $provider,
        private ?string $requestedProvider,
        private bool $providerFallbackUsed,
        private ExpenseConversionRateType $rateType,
        private string $convertedAmount,
        private DateTimeImmutable $calculatedAt,
        private int $version,
        private ?ExpenseConversionId $supersedesConversionId,
        private ?DateTimeImmutable $supersededAt,
    ) {}

    public static function create(
        FamilyId $familyId,
        ExpenseId $expenseId,
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        ?ExchangeRateId $exchangeRateId,
        ExchangeRateValue $rateUsed,
        DateTimeImmutable $rateDate,
        ?string $provider,
        ?string $requestedProvider,
        bool $providerFallbackUsed,
        ExpenseConversionRateType $rateType,
        MoneyAmount $convertedAmount,
        DateTimeImmutable $calculatedAt,
        ?ExpenseConversionId $id = null,
    ): self {
        if ($sourceCurrency->equals($targetCurrency)) {
            throw new InvalidExpenseConversionException(ExpenseConversionValidationError::SAME_CURRENCY);
        }
        if (
            ($provider !== null && (trim($provider) === '' || strlen($provider) > 100))
            || ($requestedProvider !== null && (trim($requestedProvider) === '' || strlen($requestedProvider) > 100))
        ) {
            throw new InvalidExpenseConversionException(ExpenseConversionValidationError::INVALID_PROVIDER);
        }
        if (!$convertedAmount->getCurrency()->equals($targetCurrency)) {
            throw new InvalidExpenseConversionException(
                ExpenseConversionValidationError::CONVERTED_AMOUNT_CURRENCY_MISMATCH,
            );
        }
        if (
            ($rateType === ExpenseConversionRateType::AUTOMATIC && ($provider === null || $providerFallbackUsed && $requestedProvider === null))
            || ($rateType === ExpenseConversionRateType::MANUAL && (
                $exchangeRateId !== null
                || $provider !== null
                || $requestedProvider !== null
                || $providerFallbackUsed
            ))
        ) {
            throw new InvalidExpenseConversionException(ExpenseConversionValidationError::INVALID_RATE_PROVENANCE);
        }

        return new self(
            id: $id ?? ExpenseConversionId::generate(),
            familyId: $familyId,
            expenseId: $expenseId,
            sourceCurrency: $sourceCurrency,
            targetCurrency: $targetCurrency,
            exchangeRateId: $exchangeRateId,
            rateUsed: $rateUsed,
            rateDate: $rateDate->setTime(0, 0),
            provider: $provider,
            requestedProvider: $requestedProvider,
            providerFallbackUsed: $providerFallbackUsed,
            rateType: $rateType,
            convertedAmount: $convertedAmount->getMinorUnits(),
            calculatedAt: $calculatedAt,
            version: 1,
            supersedesConversionId: null,
            supersededAt: null,
        );
    }

    public function assignVersion(int $version, ?ExpenseConversionId $supersedesConversionId): void
    {
        if (
            $version < 1
            || ($version === 1 && $supersedesConversionId !== null)
            || ($version > 1 && $supersedesConversionId === null)
            || ($supersedesConversionId !== null && $this->id->equals($supersedesConversionId))
        ) {
            throw new InvalidExpenseConversionException(ExpenseConversionValidationError::INVALID_VERSION);
        }

        $this->version = $version;
        $this->supersedesConversionId = $supersedesConversionId;
    }

    public function restoreVersion(
        int $version,
        ?ExpenseConversionId $supersedesConversionId,
        ?DateTimeImmutable $supersededAt,
    ): self {
        $this->assignVersion($version, $supersedesConversionId);
        if ($supersededAt !== null) {
            $this->supersede($supersededAt);
        }

        return $this;
    }

    public function supersede(DateTimeImmutable $supersededAt): void
    {
        if ($this->supersededAt !== null) {
            throw new InvalidExpenseConversionException(ExpenseConversionValidationError::ALREADY_SUPERSEDED);
        }
        if ($supersededAt < $this->calculatedAt) {
            throw new InvalidExpenseConversionException(ExpenseConversionValidationError::INVALID_SUPERSESSION_TIME);
        }

        $this->supersededAt = $supersededAt;
    }

    public function isApplicableTo(CurrencyCode $sourceCurrency, CurrencyCode $targetCurrency): bool
    {
        return $this->supersededAt === null
            && $this->sourceCurrency->equals($sourceCurrency)
            && $this->targetCurrency->equals($targetCurrency);
    }

    public function getId(): ExpenseConversionId
    {
        return $this->id;
    }

    public function getFamilyId(): FamilyId
    {
        return $this->familyId;
    }

    public function getExpenseId(): ExpenseId
    {
        return $this->expenseId;
    }

    public function getSourceCurrency(): CurrencyCode
    {
        return $this->sourceCurrency;
    }

    public function getTargetCurrency(): CurrencyCode
    {
        return $this->targetCurrency;
    }

    public function getExchangeRateId(): ?ExchangeRateId
    {
        return $this->exchangeRateId;
    }

    public function getRateUsed(): ExchangeRateValue
    {
        return $this->rateUsed;
    }

    public function getRateDate(): DateTimeImmutable
    {
        return $this->rateDate;
    }

    public function getProvider(): ?string
    {
        return $this->provider;
    }

    public function getRequestedProvider(): ?string
    {
        return $this->requestedProvider;
    }

    public function isProviderFallbackUsed(): bool
    {
        return $this->providerFallbackUsed;
    }

    public function getRateType(): ExpenseConversionRateType
    {
        return $this->rateType;
    }

    public function getConvertedAmount(): MoneyAmount
    {
        return MoneyAmount::fromMinorUnitsAllowZero($this->convertedAmount, $this->targetCurrency);
    }

    public function getCalculatedAt(): DateTimeImmutable
    {
        return $this->calculatedAt;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getSupersedesConversionId(): ?ExpenseConversionId
    {
        return $this->supersedesConversionId;
    }

    public function getSupersededAt(): ?DateTimeImmutable
    {
        return $this->supersededAt;
    }

    public function isSuperseded(): bool
    {
        return $this->supersededAt !== null;
    }
}
