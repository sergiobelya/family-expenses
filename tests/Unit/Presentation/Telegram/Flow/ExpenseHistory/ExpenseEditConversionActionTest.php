<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Currency\Application\Command\RequestExchangeRateResolutionCommand;
use App\Currency\Application\RateResolution\ExchangeRateResolution;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use App\Expense\Application\Draft\ExpenseConversionDraft;
use App\Expense\Application\Draft\ExpenseConversionLookupStatus;
use App\Expense\Application\Conversion\ExpenseConversionLookupKeyGenerator;
use App\Expense\Application\ExpenseConversionSnapshot;
use App\Family\Application\Query\FamilySettingsView;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditConversionAction;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditSession;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

#[CoversClass(ExpenseEditConversionAction::class)]
final class ExpenseEditConversionActionTest extends TestCase
{
    public function testReusesSavedRateForAmountOnlyEdit(): void
    {
        $context = $this->context();
        $date = new DateTimeImmutable('2026-03-10T00:00:00+00:00');
        $savedRate = ExpenseConversionSnapshot::manual(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('PLN'),
            ExchangeRateValue::fromString('4.25'),
            $date,
        );
        $session = $this->session($date, $savedRate)->withAmount('20.00');
        $request = $this->createMock(MessageBusDispatcherInterface::class);
        $request->expects(self::never())->method('dispatchCommand');

        $prepared = (new ExpenseEditConversionAction($request, new NullLogger(), new ExpenseConversionLookupKeyGenerator()))->prepare($context, $session, 201);
        $conversionDraft = $prepared->conversionDraft;
        self::assertNotNull($conversionDraft);

        self::assertSame(ExpenseConversionLookupStatus::AVAILABLE, $conversionDraft->lookupStatus);
        self::assertSame('4.25', (string) $conversionDraft->selectedSnapshot()?->rateUsed);
        self::assertSame('20.00', $prepared->amount);
    }

    public function testCurrencyAndDateChangesRequestNewRate(): void
    {
        $context = $this->context();
        $date = new DateTimeImmutable('2026-03-10T00:00:00+00:00');
        $savedRate = ExpenseConversionSnapshot::manual(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('PLN'),
            ExchangeRateValue::fromString('4.25'),
            $date,
        );
        $request = $this->createMock(MessageBusDispatcherInterface::class);
        $request->expects(self::exactly(2))
            ->method('dispatchCommand')
            ->willReturnCallback(static fn(RequestExchangeRateResolutionCommand $lookup): ExchangeRateResolution
                => ExchangeRateResolution::unavailable($lookup->requestedRateDate));
        $action = new ExpenseEditConversionAction($request, new NullLogger(), new ExpenseConversionLookupKeyGenerator());

        $currencyChanged = $action->prepare($context, $this->session($date, $savedRate)->withCurrency('USD'), 202);
        $dateChanged = $action->prepare(
            $context,
            $this->session($date, $savedRate)->withPurchaseDate(new DateTimeImmutable('2026-03-11T00:00:00+00:00')),
            203,
        );
        $currencyConversion = $currencyChanged->conversionDraft;
        $dateConversion = $dateChanged->conversionDraft;
        self::assertNotNull($currencyConversion);
        self::assertNotNull($dateConversion);

        self::assertSame(ExpenseConversionLookupStatus::UNAVAILABLE, $currencyConversion->lookupStatus);
        self::assertSame('USD', (string) $currencyConversion->sourceCurrency);
        self::assertSame(ExpenseConversionLookupStatus::UNAVAILABLE, $dateConversion->lookupStatus);
        self::assertSame('2026-03-11', $dateConversion->purchaseDate->format('Y-m-d'));
        self::assertNull($dateConversion->selectedSnapshot());
    }

    public function testManualRateCanBeSelectedAfterAutomaticRateIsUnavailable(): void
    {
        $context = $this->context();
        $date = new DateTimeImmutable('2026-03-10T00:00:00+00:00');
        $request = $this->createMock(MessageBusDispatcherInterface::class);
        $request->method('dispatchCommand')->willReturn(ExchangeRateResolution::unavailable($date));
        $action = new ExpenseEditConversionAction($request, new NullLogger(), new ExpenseConversionLookupKeyGenerator());
        $prepared = $action->prepare($context, $this->session($date), 204);

        $selected = $action->useManualRate($context, $prepared, ExchangeRateValue::fromString('4.1'));

        self::assertNotNull($selected);
        $conversionDraft = $selected->conversionDraft;
        self::assertNotNull($conversionDraft);
        self::assertSame(ExpenseConversionLookupStatus::AVAILABLE, $conversionDraft->lookupStatus);
        self::assertSame('4.1', (string) $conversionDraft->selectedSnapshot()?->rateUsed);
    }

    public function testTechnicalFailureIsDistinctAndCanBeRetried(): void
    {
        $context = $this->context();
        $date = new DateTimeImmutable('2026-03-10T00:00:00+00:00');
        $requests = [];
        $rateRequest = $this->createMock(MessageBusDispatcherInterface::class);
        $rateRequest->expects(self::exactly(2))
            ->method('dispatchCommand')
            ->willReturnCallback(static function (RequestExchangeRateResolutionCommand $request) use (&$requests): ExchangeRateResolution {
                $requests[] = $request;
                if (count($requests) === 1) {
                    throw new RuntimeException('provider unavailable');
                }

                return ExchangeRateResolution::unavailable($request->requestedRateDate);
            });
        $action = new ExpenseEditConversionAction($rateRequest, new NullLogger(), new ExpenseConversionLookupKeyGenerator());

        $failed = $action->prepare($context, $this->session($date), 205);
        $failedStatus = $failed->conversionDraft?->lookupStatus;
        $retried = $action->retry($context, $failed, 206);

        self::assertSame(ExpenseConversionLookupStatus::TECHNICAL_FAILURE, $failedStatus);
        self::assertNotNull($retried);
        self::assertSame(ExpenseConversionLookupStatus::UNAVAILABLE, $retried->conversionDraft?->lookupStatus);
        self::assertNotSame($requests[0]->idempotencyKey, $requests[1]->idempotencyKey);
    }

    public function testSameCurrencyEditRefreshesFamilySettingsBeforeSaveReview(): void
    {
        $context = $this->context();
        $session = $this->session(
            new DateTimeImmutable('2026-03-10T00:00:00+00:00'),
            currency: 'PLN',
            provider: 'nbp',
            timezone: 'Europe/Warsaw',
        );
        $request = $this->createMock(MessageBusDispatcherInterface::class);
        $request->expects(self::never())->method('dispatchCommand');

        $prepared = (new ExpenseEditConversionAction($request, new NullLogger(), new ExpenseConversionLookupKeyGenerator()))->prepare($context, $session, 207);

        self::assertSame($session->revision + 1, $prepared->revision);
        self::assertSame('PLN', $prepared->reportingCurrencySnapshot);
        self::assertSame('ECB', $prepared->providerSnapshot);
        self::assertSame('UTC', (string) $prepared->timezoneSnapshot);
        self::assertNull($prepared->conversionDraft);
    }

    public function testRetriesSettingsChangedOutcomeWhenFamilySettingsReturnToRequestedValues(): void
    {
        $context = $this->context();
        $date = new DateTimeImmutable('2026-03-10T00:00:00+00:00');
        $conversionDraft = new ExpenseConversionDraft(
            sourceCurrency: CurrencyCode::fromString('EUR'),
            targetCurrency: CurrencyCode::fromString('PLN'),
            purchaseDate: $date,
            requestedProvider: 'ecb',
            draftRevision: 0,
            lookupStatus: ExpenseConversionLookupStatus::SETTINGS_CHANGED,
            requestedTimezone: Timezone::fromString('UTC'),
        );
        $session = $this->session($date)->withConversionDraft($conversionDraft);
        $request = $this->createMock(MessageBusDispatcherInterface::class);
        $request->expects(self::once())
            ->method('dispatchCommand')
            ->willReturnCallback(static fn(RequestExchangeRateResolutionCommand $lookup): ExchangeRateResolution
                => ExchangeRateResolution::unavailable($lookup->requestedRateDate));

        $prepared = (new ExpenseEditConversionAction($request, new NullLogger(), new ExpenseConversionLookupKeyGenerator()))->prepare($context, $session, 208);
        $preparedDraft = $prepared->conversionDraft;
        self::assertNotNull($preparedDraft);

        self::assertSame(1, $preparedDraft->lookupAttempt);
        self::assertSame(ExpenseConversionLookupStatus::UNAVAILABLE, $preparedDraft->lookupStatus);
    }

    private function context(): TelegramFamilyMemberContext
    {
        $user = new User(101);
        $userContext = new TelegramUserContext($user, 'en', 101, 200);
        $family = Family::create(
            'Test family',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('PLN'),
            ExchangeRateProvider::fromString('ecb'),
        );

        return new TelegramFamilyMemberContext($userContext, FamilySettingsView::fromFamily($family));
    }

    private function session(
        DateTimeImmutable $date,
        ?ExpenseConversionSnapshot $previous = null,
        string $currency = 'EUR',
        string $provider = 'ecb',
        string $timezone = 'UTC',
    ): ExpenseEditSession {
        return new ExpenseEditSession(
            token: bin2hex(random_bytes(12)),
            expenseId: ExpenseId::generate(),
            storeId: StoreId::generate(),
            storeName: 'Market',
            amount: '10.00',
            currency: $currency,
            purchaseDate: $date,
            allocations: [],
            previousConversion: $previous,
            expenseVersion: 4,
            reportingCurrencySnapshot: 'PLN',
            providerSnapshot: $provider,
            timezoneSnapshot: Timezone::fromString($timezone),
        );
    }
}
