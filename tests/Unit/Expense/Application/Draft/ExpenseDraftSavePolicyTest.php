<?php

namespace App\Tests\Unit\Expense\Application\Draft;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\Draft\ExpenseConversionDraft;
use App\Expense\Application\Draft\ExpenseConversionLookupStatus;
use App\Expense\Application\Draft\ExpenseDraft;
use App\Expense\Application\Draft\ExpenseDraftSavePolicy;
use App\Expense\Application\ExpenseConversionSnapshot;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;
use App\Expense\Domain\ValueObject\ExpenseConversionRateType;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExpenseDraftSavePolicy::class)]
final class ExpenseDraftSavePolicyTest extends TestCase
{
    public function testIncompleteDraftCannotBeSaved(): void
    {
        $draft = ExpenseDraft::createNew(
            UserId::generate(),
            FamilyId::generate(),
            new DateTimeImmutable('2026-03-10T00:00:00+00:00'),
        );

        self::assertNull((new ExpenseDraftSavePolicy())->select($draft, CurrencyCode::fromString('PLN'), null));
    }

    public function testSameNormalizedCurrencyDoesNotRequireConversion(): void
    {
        $draft = $this->completeDraft('pln');

        $decision = (new ExpenseDraftSavePolicy())->select($draft, CurrencyCode::fromString('PLN'), null);

        self::assertNotNull($decision);
        self::assertNull($decision->conversion);
        self::assertNull($decision->requestedProvider);
        self::assertFalse($decision->saveWithoutConversion);
    }

    public function testSaveWithoutConversionIsAllowedOnlyAfterLookupFailure(): void
    {
        $draft = $this->completeDraft('EUR');
        $draft->setConversionDraft($this->conversionDraft(ExpenseConversionLookupStatus::UNAVAILABLE));

        $decision = (new ExpenseDraftSavePolicy())->select($draft, CurrencyCode::fromString('PLN'), true);

        self::assertNotNull($decision);
        self::assertNull($decision->conversion);
        self::assertSame('ecb', $decision->requestedProvider);
        self::assertTrue($decision->saveWithoutConversion);
        self::assertNull((new ExpenseDraftSavePolicy())->select($draft, CurrencyCode::fromString('PLN'), false));
    }

    public function testAvailableConversionIsSelectedForSave(): void
    {
        $draft = $this->completeDraft('EUR');
        $date = new DateTimeImmutable('2026-03-10T00:00:00+00:00');
        $snapshot = ExpenseConversionSnapshot::manual(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('PLN'),
            ExchangeRateValue::fromString('4.25'),
            $date,
        );
        $draft->setConversionDraft(new ExpenseConversionDraft(
            sourceCurrency: CurrencyCode::fromString('EUR'),
            targetCurrency: CurrencyCode::fromString('PLN'),
            purchaseDate: $date,
            requestedProvider: 'ecb',
            draftRevision: $draft->revision,
            lookupStatus: ExpenseConversionLookupStatus::AVAILABLE,
            manualSnapshot: $snapshot,
            selectedRateType: ExpenseConversionRateType::MANUAL,
            requestedTimezone: Timezone::fromString('UTC'),
        ));

        $decision = (new ExpenseDraftSavePolicy())->select($draft, CurrencyCode::fromString('PLN'), null);

        self::assertNotNull($decision);
        self::assertSame($snapshot, $decision->conversion);
        self::assertSame('ecb', $decision->requestedProvider);
        self::assertFalse($decision->saveWithoutConversion);
    }

    private function completeDraft(string $currency): ExpenseDraft
    {
        $now = new DateTimeImmutable('2026-03-10T00:00:00+00:00');
        $draft = ExpenseDraft::createNew(UserId::generate(), FamilyId::generate(), $now);
        $draft->setStore(StoreId::generate());
        $draft->setAmount('10.00', $currency);
        $draft->setPurchaseDate($now);
        $draft->setCategoryAllocations([new ExpenseAllocationData(CategoryId::generate(), '10.00')]);

        return $draft;
    }

    private function conversionDraft(ExpenseConversionLookupStatus $status): ExpenseConversionDraft
    {
        return new ExpenseConversionDraft(
            sourceCurrency: CurrencyCode::fromString('EUR'),
            targetCurrency: CurrencyCode::fromString('PLN'),
            purchaseDate: new DateTimeImmutable('2026-03-10T00:00:00+00:00'),
            requestedProvider: 'ecb',
            draftRevision: 0,
            lookupStatus: $status,
            requestedTimezone: Timezone::fromString('UTC'),
        );
    }
}
