<?php

namespace App\Tests\Unit\Expense\Domain\Entity;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Currency\Domain\ValueObject\ExchangeRateId;
use App\Currency\Domain\ValueObject\ExchangeRateValue;
use App\Expense\Domain\Entity\ExpenseConversion;
use App\Expense\Domain\Exception\ExpenseConversionValidationError;
use App\Expense\Domain\Exception\InvalidExpenseConversionException;
use App\Expense\Domain\ValueObject\ExpenseConversionId;
use App\Expense\Domain\ValueObject\ExpenseConversionRateType;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ExpenseConversionTest extends TestCase
{
    public function testCreatesManualConversionWithoutProviderReference(): void
    {
        $conversion = $this->createConversion(
            rateType: ExpenseConversionRateType::MANUAL,
            provider: null,
            requestedProvider: null,
            rateUsed: ExchangeRateValue::fromString('1.234567890123456789'),
            convertedAmount: MoneyAmount::fromMinorUnits('12345678901234567890', CurrencyCode::fromString('USD')),
        );

        self::assertNull($conversion->getExchangeRateId());
        self::assertNull($conversion->getProvider());
        self::assertNull($conversion->getRequestedProvider());
        self::assertFalse($conversion->isProviderFallbackUsed());
        self::assertSame('12345678901234567890', $conversion->getConvertedAmount()->getMinorUnits());
        self::assertSame('1.234567890123456789', (string) $conversion->getRateUsed());
    }

    public function testCreatesAutomaticConversionWithProviderFallbackProvenance(): void
    {
        $exchangeRateId = ExchangeRateId::generate();
        $conversion = $this->createConversion(
            rateType: ExpenseConversionRateType::AUTOMATIC,
            exchangeRateId: $exchangeRateId,
            provider: 'frankfurter',
            requestedProvider: 'nbp',
            providerFallbackUsed: true,
        );

        self::assertSame($exchangeRateId, $conversion->getExchangeRateId());
        self::assertSame('frankfurter', $conversion->getProvider());
        self::assertSame('nbp', $conversion->getRequestedProvider());
        self::assertTrue($conversion->isProviderFallbackUsed());
        self::assertSame('2026-12-06', $conversion->getRateDate()->format('Y-m-d'));
    }

    public function testCurrentDateAutomaticConversionCanKeepItsRateSnapshotWithoutPersistentRateId(): void
    {
        $conversion = $this->createConversion(
            rateType: ExpenseConversionRateType::AUTOMATIC,
            provider: 'ECB',
            requestedProvider: 'ecb',
        );

        self::assertNull($conversion->getExchangeRateId());
        self::assertSame('ECB', $conversion->getProvider());
        self::assertSame('1.25', (string) $conversion->getRateUsed());
    }

    public function testApplicabilityRequiresMatchingCurrenciesAndAnActiveVersion(): void
    {
        $conversion = $this->createConversion();

        self::assertTrue($conversion->isApplicableTo(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
        ));
        self::assertFalse($conversion->isApplicableTo(
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('USD'),
        ));
        self::assertFalse($conversion->isApplicableTo(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('PLN'),
        ));

        $conversion->supersede(new DateTimeImmutable('2026-12-08T12:00:00+00:00'));

        self::assertFalse($conversion->isApplicableTo(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
        ));
    }

    public function testSupersedesConversionWithAnExplicitNextVersion(): void
    {
        $previousId = ExpenseConversionId::generate();
        $replacement = $this->createConversion(id: ExpenseConversionId::generate());
        $replacement->assignVersion(2, $previousId);
        $supersedesId = $replacement->getSupersedesConversionId();

        self::assertSame(2, $replacement->getVersion());
        self::assertNotNull($supersedesId);
        self::assertTrue($previousId->equals($supersedesId));
        self::assertFalse($replacement->isSuperseded());
    }

    public function testRejectsSameCurrencyConversions(): void
    {
        $this->expectException(InvalidExpenseConversionException::class);
        $this->expectExceptionMessage(ExpenseConversionValidationError::SAME_CURRENCY->value);

        $this->createConversion(targetCurrency: CurrencyCode::fromString('EUR'));
    }

    public function testRejectsManualConversionWithAutomaticProviderProvenance(): void
    {
        $this->expectException(InvalidExpenseConversionException::class);
        $this->expectExceptionMessage(ExpenseConversionValidationError::INVALID_RATE_PROVENANCE->value);

        $this->createConversion(
            rateType: ExpenseConversionRateType::MANUAL,
            provider: 'ECB',
        );
    }

    public function testRejectsAutomaticConversionWithoutEffectiveProvider(): void
    {
        $this->expectException(InvalidExpenseConversionException::class);
        $this->expectExceptionMessage(ExpenseConversionValidationError::INVALID_RATE_PROVENANCE->value);

        $this->createConversion(
            rateType: ExpenseConversionRateType::AUTOMATIC,
            provider: null,
            requestedProvider: null,
        );
    }

    public function testRejectsConvertedAmountInAnotherCurrency(): void
    {
        $this->expectException(InvalidExpenseConversionException::class);
        $this->expectExceptionMessage(ExpenseConversionValidationError::CONVERTED_AMOUNT_CURRENCY_MISMATCH->value);

        $this->createConversion(
            convertedAmount: MoneyAmount::fromDecimal('10', CurrencyCode::fromString('PLN')),
        );
    }

    public function testDoesNotAllowSupersessionBeforeCalculationOrTwice(): void
    {
        $conversion = $this->createConversion();

        try {
            $conversion->supersede(new DateTimeImmutable('2026-12-07T09:59:59+00:00'));
            self::fail('Expected an invalid supersession time to be rejected.');
        } catch (InvalidExpenseConversionException $exception) {
            self::assertSame(ExpenseConversionValidationError::INVALID_SUPERSESSION_TIME, $exception->reason);
        }

        $supersededAt = new DateTimeImmutable('2026-12-08T12:00:00+00:00');
        $conversion->supersede($supersededAt);
        self::assertSame($supersededAt, $conversion->getSupersededAt());

        $this->expectException(InvalidExpenseConversionException::class);
        $this->expectExceptionMessage(ExpenseConversionValidationError::ALREADY_SUPERSEDED->value);
        $conversion->supersede($supersededAt);
    }

    private function createConversion(
        ExpenseConversionRateType $rateType = ExpenseConversionRateType::AUTOMATIC,
        CurrencyCode $targetCurrency = new CurrencyCode('USD'),
        ?ExchangeRateId $exchangeRateId = null,
        ?string $provider = 'ECB',
        ?string $requestedProvider = 'ecb',
        bool $providerFallbackUsed = false,
        ?ExchangeRateValue $rateUsed = null,
        ?MoneyAmount $convertedAmount = null,
        ?ExpenseConversionId $id = null,
    ): ExpenseConversion {
        return ExpenseConversion::create(
            familyId: FamilyId::fromString('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d1'),
            expenseId: ExpenseId::fromString('019ba2a3-4f13-7b6e-9fd9-aee42d90a6d2'),
            sourceCurrency: CurrencyCode::fromString('EUR'),
            targetCurrency: $targetCurrency,
            exchangeRateId: $exchangeRateId,
            rateUsed: $rateUsed ?? ExchangeRateValue::fromString('1.25'),
            rateDate: new DateTimeImmutable('2026-12-06T15:00:00+00:00'),
            provider: $provider,
            requestedProvider: $requestedProvider,
            providerFallbackUsed: $providerFallbackUsed,
            rateType: $rateType,
            convertedAmount: $convertedAmount ?? MoneyAmount::fromDecimal('12.50', $targetCurrency),
            calculatedAt: new DateTimeImmutable('2026-12-07T10:00:00+00:00'),
            id: $id,
        );
    }
}
