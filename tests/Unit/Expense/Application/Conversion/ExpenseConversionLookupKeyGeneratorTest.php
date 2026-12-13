<?php

namespace App\Tests\Unit\Expense\Application\Conversion;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\Conversion\ExpenseConversionLookupKeyGenerator;
use App\Expense\Application\Draft\ExpenseConversionDraft;
use App\Expense\Application\Draft\ExpenseConversionLookupStatus;
use App\Expense\Application\Draft\ExpenseDraft;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExpenseConversionLookupKeyGenerator::class)]
final class ExpenseConversionLookupKeyGeneratorTest extends TestCase
{
    public function testDraftLookupKeyIsStableAndReusesAnActiveLookupKey(): void
    {
        $draft = $this->draft();
        $conversion = $this->conversion($draft->revision);
        $generator = new ExpenseConversionLookupKeyGenerator();

        $key = $generator->forDraft($draft, $conversion);

        self::assertSame($this->expectedDraftKey($draft), $key);
        $conversion->beginLookup($key, $draft->revision, 'ecb');
        self::assertSame($key, $generator->forDraft($draft, $conversion));
    }

    public function testEditLookupKeyIsStableAndReusesAnActiveLookupKey(): void
    {
        $conversion = $this->conversion(3);
        $generator = new ExpenseConversionLookupKeyGenerator();

        $key = $generator->forEdit('edit-token', 3, $conversion);

        self::assertSame(hash('sha256', implode(':', [
            'expense-edit',
            'edit-token',
            '3',
            'EUR',
            'PLN',
            '2026-03-10',
            'ecb',
            'UTC',
            '0',
        ])), $key);
        $conversion->beginLookup($key, 3, 'ecb');
        self::assertSame($key, $generator->forEdit('edit-token', 4, $conversion));
    }

    private function draft(): ExpenseDraft
    {
        $now = new DateTimeImmutable('2026-03-10T00:00:00+00:00');
        $draft = ExpenseDraft::createNew(UserId::generate(), FamilyId::generate(), $now);
        $draft->setAmount('10.00', 'EUR');
        $draft->setPurchaseDate($now);

        return $draft;
    }

    private function conversion(int $revision): ExpenseConversionDraft
    {
        return new ExpenseConversionDraft(
            sourceCurrency: CurrencyCode::fromString('EUR'),
            targetCurrency: CurrencyCode::fromString('PLN'),
            purchaseDate: new DateTimeImmutable('2026-03-10T00:00:00+00:00'),
            requestedProvider: 'ecb',
            draftRevision: $revision,
            lookupStatus: ExpenseConversionLookupStatus::NOT_REQUESTED,
            requestedTimezone: Timezone::fromString('UTC'),
        );
    }

    private function expectedDraftKey(ExpenseDraft $draft): string
    {
        return hash('sha256', implode(':', [
            $draft->idempotencyKey,
            (string) $draft->revision,
            'EUR',
            'PLN',
            '2026-03-10',
            'ecb',
            'UTC',
            '0',
        ]));
    }
}
