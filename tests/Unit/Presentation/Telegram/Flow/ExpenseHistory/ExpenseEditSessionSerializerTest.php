<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\Timezone;
use App\Currency\Domain\ValueObject\ExchangeRateValue;
use App\Expense\Application\Draft\ExpenseConversionDraft;
use App\Expense\Application\Draft\ExpenseConversionLookupStatus;
use App\Expense\Application\ExpenseConversionSnapshot;
use App\Expense\Domain\ValueObject\ExpenseConversionRateType;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditSession;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditSessionSerializer;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExpenseEditSessionSerializer::class)]
final class ExpenseEditSessionSerializerTest extends TestCase
{
    public function testRoundTripsConversionChoiceAndExpenseVersion(): void
    {
        $date = new DateTimeImmutable('2026-03-10T00:00:00+00:00');
        $snapshot = ExpenseConversionSnapshot::manual(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('PLN'),
            ExchangeRateValue::fromString('4.25'),
            $date,
        );
        $conversionDraft = new ExpenseConversionDraft(
            sourceCurrency: CurrencyCode::fromString('EUR'),
            targetCurrency: CurrencyCode::fromString('PLN'),
            purchaseDate: $date,
            requestedProvider: 'ecb',
            draftRevision: 7,
            lookupStatus: ExpenseConversionLookupStatus::AVAILABLE,
            manualSnapshot: $snapshot,
            selectedRateType: ExpenseConversionRateType::MANUAL,
            requestedTimezone: Timezone::fromString('Europe/Warsaw'),
        );
        $session = new ExpenseEditSession(
            token: 'abcdef123456abcdef123456',
            expenseId: ExpenseId::generate(),
            storeId: StoreId::generate(),
            storeName: 'Market',
            amount: '20.00',
            currency: 'EUR',
            purchaseDate: $date,
            allocations: [],
            revision: 7,
            expenseVersion: 12,
            previousConversion: $snapshot,
            conversionDraft: $conversionDraft,
            conversionInvalidated: true,
            saveWithoutConversion: false,
            reportingCurrencySnapshot: 'PLN',
            providerSnapshot: 'ecb',
            timezoneSnapshot: Timezone::fromString('Europe/Warsaw'),
        );

        $restored = ExpenseEditSessionSerializer::restore(ExpenseEditSessionSerializer::serialize($session));

        self::assertNotNull($restored);
        $conversionDraft = $restored->conversionDraft;
        self::assertNotNull($conversionDraft);
        self::assertSame(12, $restored->expenseVersion);
        self::assertTrue($restored->conversionInvalidated);
        self::assertSame('PLN', $restored->reportingCurrencySnapshot);
        self::assertSame('ecb', $restored->providerSnapshot);
        self::assertSame('Europe/Warsaw', (string) $restored->timezoneSnapshot);
        self::assertSame('4.25', (string) $restored->previousConversion?->rateUsed);
        self::assertSame(ExpenseConversionLookupStatus::AVAILABLE, $conversionDraft->lookupStatus);
        self::assertSame(ExpenseConversionRateType::MANUAL, $conversionDraft->selectedRateType);
        self::assertSame('Europe/Warsaw', (string) $conversionDraft->requestedTimezone);
    }

    public function testRestoresLegacySessionButUsesStaleVersionForSaveProtection(): void
    {
        $session = new ExpenseEditSession(
            token: 'abcdef123456abcdef123456',
            expenseId: ExpenseId::generate(),
            storeId: StoreId::generate(),
            storeName: 'Market',
            amount: '20.00',
            currency: 'PLN',
            purchaseDate: new DateTimeImmutable('2026-03-10T00:00:00+00:00'),
            allocations: [],
        );
        $serialized = ExpenseEditSessionSerializer::serialize($session);
        unset(
            $serialized['expense_version'],
            $serialized['previous_conversion'],
            $serialized['conversion_draft'],
            $serialized['conversion_invalidated'],
            $serialized['save_without_conversion'],
        );

        $restored = ExpenseEditSessionSerializer::restore($serialized);

        self::assertNotNull($restored);
        self::assertSame(0, $restored->expenseVersion);
        self::assertNull($restored->conversionDraft);
        self::assertFalse($restored->conversionInvalidated);
    }
}
