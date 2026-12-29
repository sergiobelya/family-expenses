<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Domain\ValueObject\CommandExecutionId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\Timezone;
use App\Currency\Application\Api\ExchangeRateReadModel;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Currency\Application\Command\RequestExchangeRateResolutionCommand;
use App\Currency\Application\RateResolution\ExchangeRateResolution;
use App\Currency\Application\RateResolution\ResolveExchangeRateMessage;
use App\Currency\Domain\Entity\ExchangeRate;
use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Expense\Application\Conversion\ExpenseConversionCalculator;
use App\Expense\Application\Conversion\ExpenseConversionLookupKeyGenerator;
use App\Expense\Application\Draft\ExpenseConversionDraft;
use App\Expense\Application\Draft\ExpenseConversionLookupStatus;
use App\Expense\Application\Draft\ExpenseDraftRepositoryInterface;
use App\Expense\Application\Draft\ExpenseDraftSavePolicy;
use App\Expense\Application\ExpenseConversionSnapshot;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;
use App\Expense\Domain\ValueObject\ExpenseConversionRateType;
use App\Expense\Application\ExpenseAuthorizationService;
use App\Expense\Application\ExpenseDraftService;
use App\Expense\Domain\Repository\ExpenseSaveAttemptRepositoryInterface;
use App\Family\Domain\Entity\Family;
use App\Family\Application\Query\FamilySettingsView;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\Flow\Expense\ExpenseConversionReviewAction;
use App\Presentation\Telegram\Flow\Expense\ExpenseConversionReviewPresenter;
use App\Presentation\Telegram\Flow\Expense\ExpenseConversionReviewStateStore;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftCallbackData;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftInteractionStateRepositoryInterface;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftSession;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftStep;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

#[CoversClass(ExpenseConversionReviewAction::class)]
#[CoversClass(ExpenseConversionReviewPresenter::class)]
final class ExpenseConversionReviewActionTest extends TestCase
{
    public function testCacheHitSelectsAutomaticRateAndStoresItInDraft(): void
    {
        $context = $this->context();
        $session = $this->session($context);
        $rateDate = new DateTimeImmutable('2026-12-07', new DateTimeZone('UTC'));
        $rate = ExchangeRate::create(
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('USD'),
            ExchangeRateValue::fromString('0.25'),
            $rateDate,
            $rateDate,
            null,
            'nbp',
            'frankfurter',
            $rateDate,
        );
        $request = $this->createMock(MessageBusDispatcherInterface::class);
        $request->expects(self::once())
            ->method('dispatchCommand')
            ->with(self::isInstanceOf(RequestExchangeRateResolutionCommand::class))
            ->willReturn(ExchangeRateResolution::rateFound($rateDate, $rate, true, true));
        $logger = $this->createMock(LoggerInterface::class);
        $loggedException = null;
        $logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$loggedException): void {
            $loggedException = $context['exception'] ?? null;
        });
        $action = $this->action($request, $logger);

        $action->prepare($context, $session, 101);

        if ($loggedException instanceof Throwable) {
            self::fail($loggedException::class . ': ' . $loggedException->getMessage());
        }
        $conversion = $session->draft->conversionDraft;
        self::assertNotNull($conversion);
        self::assertSame(ExpenseConversionLookupStatus::AVAILABLE, $conversion->lookupStatus);
        $snapshot = $conversion->selectedSnapshot();
        self::assertNotNull($snapshot);
        self::assertSame('0.25', (string) $snapshot->rateUsed);
        self::assertTrue($snapshot->providerFallbackUsed);
        self::assertNull($conversion->lookupIdempotencyKey);
    }

    public function testPendingLookupSurvivesChangesToNonRateDraftFields(): void
    {
        $context = $this->context();
        $session = $this->session($context);
        $date = $session->draft->purchaseDate;
        self::assertNotNull($date);
        $execution = new CommandExecution(
            CommandExecutionId::generate(),
            'lookup-execution-key',
            ResolveExchangeRateMessage::TYPE,
            [],
            CommandExecutionStatus::PENDING,
            null,
            $date,
            null,
            null,
        );
        $lookupKeys = [];
        $request = $this->createMock(MessageBusDispatcherInterface::class);
        $request->expects(self::exactly(2))
            ->method('dispatchCommand')
            ->with(self::callback(static function (RequestExchangeRateResolutionCommand $request) use (&$lookupKeys): bool {
                $lookupKeys[] = $request->idempotencyKey;
                return true;
            }))
            ->willReturn(ExchangeRateResolution::queued($date, $execution));
        $action = $this->action($request);

        $action->prepare($context, $session, 102);
        $conversion = $session->draft->conversionDraft;
        self::assertNotNull($conversion);
        $lookupKey = $conversion->lookupIdempotencyKey;
        self::assertNotNull($lookupKey);

        $session->draft->setAmount('200.00', 'PLN');
        $session->draft->setStore(StoreId::generate());
        $session->draft->setCategoryAllocations([
            new ExpenseAllocationData(CategoryId::generate(), '200.00'),
        ]);
        $action->prepare($context, $session, 102);

        self::assertSame($lookupKey, $conversion->lookupIdempotencyKey);
        self::assertSame($session->draft->revision, $conversion->draftRevision);
        self::assertSame([$lookupKey, $lookupKey], $lookupKeys);

        $rate = ExchangeRate::create(
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('USD'),
            ExchangeRateValue::fromString('0.25'),
            $date,
            $date,
            null,
            'nbp',
            'nbp',
            $date,
        );

        self::assertTrue($action->applyResolution(
            $context,
            $session,
            $lookupKey,
            ExchangeRateResolution::rateFound($date, $rate, false, false),
        ));
        self::assertSame(ExpenseConversionLookupStatus::AVAILABLE, $conversion->lookupStatus);
        $snapshot = $conversion->selectedSnapshot();
        self::assertNotNull($snapshot);
        self::assertSame('0.25', (string) $snapshot->rateUsed);
        $amount = $session->draft->amount;
        $currency = $session->draft->currency;
        self::assertNotNull($amount);
        self::assertNotNull($currency);
        self::assertSame(
            '50',
            (new ExpenseConversionCalculator())->convert($amount, CurrencyCode::fromString($currency), $snapshot)
                ->toDecimalString(),
        );
    }

    public function testPendingLookupResultIsRejectedAfterPurchaseDateChanges(): void
    {
        $context = $this->context();
        $session = $this->session($context);
        $date = $session->draft->purchaseDate;
        self::assertNotNull($date);
        $conversion = new ExpenseConversionDraft(
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('USD'),
            $date,
            'nbp',
            $session->draft->revision,
            ExpenseConversionLookupStatus::LOOKING_UP,
            'old-lookup-key',
        );
        $session->draft->setConversionDraft($conversion);
        $session->draft->setPurchaseDate($date->modify('+1 day'));
        $action = $this->action($this->createMock(MessageBusDispatcherInterface::class));
        $rate = ExchangeRate::create(
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('USD'),
            ExchangeRateValue::fromString('0.25'),
            $date,
            $date,
            null,
            'nbp',
            'nbp',
            $date,
        );

        self::assertFalse($action->applyResolution(
            $context,
            $session,
            'old-lookup-key',
            ExchangeRateResolution::rateFound($date, $rate, false, false),
        ));
        self::assertNull($session->draft->conversionDraft);
    }

    public function testConfirmedUnavailableRateIsDifferentFromTechnicalFailure(): void
    {
        $context = $this->context();
        $session = $this->session($context);
        $date = $session->draft->purchaseDate;
        self::assertNotNull($date);
        $request = $this->createMock(MessageBusDispatcherInterface::class);
        $request->method('dispatchCommand')->willReturn(ExchangeRateResolution::unavailable($date));

        $this->action($request)->prepare($context, $session, 103);

        self::assertSame(ExpenseConversionLookupStatus::UNAVAILABLE, $session->draft->conversionDraft?->lookupStatus);
    }

    public function testProviderErrorIsRecordedAsTechnicalFailure(): void
    {
        $context = $this->context();
        $session = $this->session($context);
        $request = $this->createMock(MessageBusDispatcherInterface::class);
        $request->method('dispatchCommand')->willThrowException(new RuntimeException('provider timeout'));

        $this->action($request)->prepare($context, $session, 104);

        self::assertSame(ExpenseConversionLookupStatus::TECHNICAL_FAILURE, $session->draft->conversionDraft?->lookupStatus);
    }

    public function testTechnicalFailureCanBeRetriedWithANewIdempotencyKey(): void
    {
        $context = $this->context();
        $session = $this->session($context);
        $date = $session->draft->purchaseDate;
        self::assertNotNull($date);
        $keys = [];
        $execution = static fn(string $key): CommandExecution => new CommandExecution(
            CommandExecutionId::generate(),
            $key,
            ResolveExchangeRateMessage::TYPE,
            [],
            CommandExecutionStatus::PENDING,
            null,
            $date,
            null,
            null,
        );
        $request = $this->createMock(MessageBusDispatcherInterface::class);
        $request->expects(self::exactly(2))
            ->method('dispatchCommand')
            ->with(self::callback(static function (RequestExchangeRateResolutionCommand $request) use (&$keys): bool {
                $keys[] = $request->idempotencyKey;
                return true;
            }))
            ->willReturnOnConsecutiveCalls(
                ExchangeRateResolution::queued($date, $execution('first-lookup')),
                ExchangeRateResolution::queued($date, $execution('second-lookup')),
            );
        $action = $this->action($request);

        $action->prepare($context, $session, 105);
        $firstKey = $session->draft->conversionDraft?->lookupIdempotencyKey;
        self::assertNotNull($firstKey);
        self::assertTrue($action->applyTechnicalFailure($context, $session, $firstKey));

        $action->prepare($context, $session, 105);
        self::assertSame(ExpenseConversionLookupStatus::TECHNICAL_FAILURE, $session->draft->conversionDraft?->lookupStatus);
        self::assertCount(1, $keys);

        self::assertTrue($action->retryLookup($context, $session));
        $action->prepare($context, $session, 106);

        $conversion = $session->draft->conversionDraft;
        self::assertNotNull($conversion);
        self::assertSame(ExpenseConversionLookupStatus::LOOKING_UP, $conversion->lookupStatus);
        self::assertSame(1, $conversion->lookupAttempt);
        self::assertCount(2, $keys);
        self::assertNotSame($keys[0], $keys[1]);
    }

    public function testRetryButtonIsShownOnlyForTechnicalFailure(): void
    {
        $context = $this->context();
        $session = $this->session($context);
        $date = $session->draft->purchaseDate;
        self::assertNotNull($date);
        $session->draft->setConversionDraft(new ExpenseConversionDraft(
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('USD'),
            $date,
            'nbp',
            $session->draft->revision,
            ExpenseConversionLookupStatus::TECHNICAL_FAILURE,
            requestedTimezone: Timezone::fromString('UTC'),
        ));
        $callbackData = new ExpenseDraftCallbackData();
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $key): string => $key);
        $presenter = new ExpenseConversionReviewPresenter(
            $callbackData,
            $translator,
            new MoneyAmountFormatter(),
            null,
            new ExpenseConversionCalculator(),
            new ExpenseDraftSavePolicy(),
        );

        $presentation = $presenter->review($context, $session);
        $actions = array_map(
            static fn(array $button): ?string => $callbackData->parse($button['callback'])['action'] ?? null,
            $presentation->buttons,
        );
        self::assertContains(CallbackActions::EXPENSE_RATE_RETRY, $actions);

        $conversion = $session->draft->conversionDraft;
        self::assertNotNull($conversion);
        $conversion->lookupStatus = ExpenseConversionLookupStatus::UNAVAILABLE;
        $presentation = $presenter->review($context, $session);
        $actions = array_map(
            static fn(array $button): ?string => $callbackData->parse($button['callback'])['action'] ?? null,
            $presentation->buttons,
        );
        self::assertNotContains(CallbackActions::EXPENSE_RATE_RETRY, $actions);
    }

    public function testChangedReportingCurrencyIsNotShownAsMissingRate(): void
    {
        $context = $this->context();
        $session = $this->session($context);
        $date = $session->draft->purchaseDate;
        self::assertNotNull($date);
        $request = $this->createMock(MessageBusDispatcherInterface::class);
        $request->method('dispatchCommand')->willReturn(ExchangeRateResolution::settingsChanged($date));

        $this->action($request)->prepare($context, $session, 107);

        self::assertSame(ExpenseConversionLookupStatus::SETTINGS_CHANGED, $session->draft->conversionDraft?->lookupStatus);
    }

    public function testSettingsChangedLookupIsRetriedAfterFamilyTimezoneChanges(): void
    {
        $family = $this->createFamily();
        $context = $this->context(family: $family);
        $session = $this->session($context);
        $date = $session->draft->purchaseDate;
        self::assertNotNull($date);
        $keys = [];
        $execution = static fn(string $key): CommandExecution => new CommandExecution(
            CommandExecutionId::generate(),
            $key,
            ResolveExchangeRateMessage::TYPE,
            [],
            CommandExecutionStatus::PENDING,
            null,
            $date,
            null,
            null,
        );
        $request = $this->createMock(MessageBusDispatcherInterface::class);
        $request->expects(self::exactly(2))
            ->method('dispatchCommand')
            ->with(self::callback(static function (RequestExchangeRateResolutionCommand $request) use (&$keys): bool {
                $keys[] = $request->idempotencyKey;
                return true;
            }))
            ->willReturnOnConsecutiveCalls(
                ExchangeRateResolution::queued($date, $execution('first-lookup')),
                ExchangeRateResolution::queued($date, $execution('second-lookup')),
            );
        $action = $this->action($request);

        $action->prepare($context, $session, 108);
        $firstKey = $session->draft->conversionDraft?->lookupIdempotencyKey;
        self::assertNotNull($firstKey);
        $family->updateSettings(
            (string) $family->getName(),
            Timezone::fromString('Europe/Warsaw'),
            $family->getDefaultExpenseCurrency(),
            $family->getReportingCurrency(),
            $family->getDefaultExchangeRateProvider(),
            $family->getCountryCode(),
        );
        $context = $this->context(family: $family, userContext: $context);
        self::assertFalse($action->applyResolution(
            $context,
            $session,
            $firstKey,
            ExchangeRateResolution::settingsChanged($date),
        ));

        $action->prepare($context, $session, 109);

        $conversion = $session->draft->conversionDraft;
        self::assertNotNull($conversion);
        self::assertSame(ExpenseConversionLookupStatus::LOOKING_UP, $conversion->lookupStatus);
        self::assertSame('Europe/Warsaw', (string) $conversion->requestedTimezone);
        self::assertCount(2, $keys);
        self::assertNotSame($keys[0], $keys[1]);
    }

    public function testSettingsChangedLookupIsRetriedWhenFamilySettingsReturnToRequestedValues(): void
    {
        $family = $this->createFamily();
        $context = $this->context(family: $family);
        $session = $this->session($context);
        $date = $session->draft->purchaseDate;
        self::assertNotNull($date);
        $keys = [];
        $execution = static fn(string $key): CommandExecution => new CommandExecution(
            CommandExecutionId::generate(),
            $key,
            ResolveExchangeRateMessage::TYPE,
            [],
            CommandExecutionStatus::PENDING,
            null,
            $date,
            null,
            null,
        );
        $request = $this->createMock(MessageBusDispatcherInterface::class);
        $request->expects(self::exactly(2))
            ->method('dispatchCommand')
            ->with(self::callback(static function (RequestExchangeRateResolutionCommand $request) use (&$keys): bool {
                $keys[] = $request->idempotencyKey;
                return true;
            }))
            ->willReturnOnConsecutiveCalls(
                ExchangeRateResolution::queued($date, $execution('first-lookup')),
                ExchangeRateResolution::queued($date, $execution('second-lookup')),
            );
        $action = $this->action($request);
        $timezone = Timezone::fromString($context->activeFamily->timezone);

        $action->prepare($context, $session, 110);
        $firstKey = $session->draft->conversionDraft?->lookupIdempotencyKey;
        self::assertNotNull($firstKey);

        $family->updateSettings(
            (string) $family->getName(),
            Timezone::fromString('Asia/Tokyo'),
            $family->getDefaultExpenseCurrency(),
            $family->getReportingCurrency(),
            $family->getDefaultExchangeRateProvider(),
            $family->getCountryCode(),
        );
        $family->updateSettings(
            (string) $family->getName(),
            $timezone,
            $family->getDefaultExpenseCurrency(),
            $family->getReportingCurrency(),
            $family->getDefaultExchangeRateProvider(),
            $family->getCountryCode(),
        );
        $context = $this->context(family: $family, userContext: $context);
        self::assertTrue($action->applyResolution(
            $context,
            $session,
            $firstKey,
            ExchangeRateResolution::settingsChanged($date),
        ));

        $action->prepare($context, $session, 111);

        $conversion = $session->draft->conversionDraft;
        self::assertNotNull($conversion);
        self::assertSame(ExpenseConversionLookupStatus::LOOKING_UP, $conversion->lookupStatus);
        self::assertCount(2, $keys);
        self::assertNotSame($keys[0], $keys[1]);
    }

    public function testCacheMissPersistsPendingLookupBeforeReturningToTheUser(): void
    {
        $context = $this->context();
        $session = $this->session($context);
        $date = $session->draft->purchaseDate;
        self::assertNotNull($date);
        $execution = new CommandExecution(
            CommandExecutionId::generate(),
            'lookup-execution-key',
            ResolveExchangeRateMessage::TYPE,
            [],
            CommandExecutionStatus::PENDING,
            null,
            $date,
            null,
            null,
        );
        $request = $this->createMock(MessageBusDispatcherInterface::class);
        $request->expects(self::once())
            ->method('dispatchCommand')
            ->willReturn(ExchangeRateResolution::queued($date, $execution));

        $this->action($request)->prepare($context, $session, 112);

        $conversion = $session->draft->conversionDraft;
        self::assertNotNull($conversion);
        self::assertSame(ExpenseConversionLookupStatus::LOOKING_UP, $conversion->lookupStatus);
        self::assertNotNull($conversion->lookupIdempotencyKey);
    }

    public function testManualRateCanBeSelectedForTheCurrentDraftTuple(): void
    {
        $context = $this->context();
        $session = $this->session($context);
        $date = $session->draft->purchaseDate;
        self::assertNotNull($date);
        $session->draft->setConversionDraft(new ExpenseConversionDraft(
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('USD'),
            $date,
            'nbp',
            $session->draft->revision,
            ExpenseConversionLookupStatus::UNAVAILABLE,
        ));
        $action = $this->action($this->createMock(MessageBusDispatcherInterface::class));

        $action->setManualRate($context, $session, ExchangeRateValue::fromString('0.25'));

        $conversion = $session->draft->conversionDraft;
        self::assertNotNull($conversion);
        self::assertSame(ExpenseConversionLookupStatus::AVAILABLE, $conversion->lookupStatus);
        self::assertSame(ExpenseConversionRateType::MANUAL, $conversion->selectedRateType);
        self::assertSame('0.25', (string) $conversion->selectedSnapshot()?->rateUsed);
    }

    public function testManualRatePromptUsesCurrentCurrenciesAndAutomaticRateAsExample(): void
    {
        $context = $this->context('PLN');
        $session = $this->session($context);
        $session->draft->setAmount('100.00', 'EUR');
        $date = $session->draft->purchaseDate;
        self::assertNotNull($date);
        $rate = ExchangeRate::create(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('PLN'),
            ExchangeRateValue::fromString('0.2265'),
            $date,
            $date,
            null,
            'nbp',
            'nbp',
            $date,
        );
        $snapshot = ExpenseConversionSnapshot::automatic(
            ExchangeRateReadModel::fromExchangeRate($rate),
            $date,
            'nbp',
            false,
            false,
        );
        $session->draft->setConversionDraft(new ExpenseConversionDraft(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('PLN'),
            $date,
            'nbp',
            $session->draft->revision,
            ExpenseConversionLookupStatus::AVAILABLE,
            automaticSnapshot: $snapshot,
        ));
        $parameters = $this->ratePromptParameters($context, $session);

        self::assertSame([
            '%{source_currency}' => 'EUR',
            '%{target_currency}' => 'PLN',
            '%{example_rate}' => '0.2265',
        ], $parameters);
    }

    public function testManualRatePromptUsesFallbackExampleWhenAutomaticRateIsUnavailable(): void
    {
        $context = $this->context('PLN');
        $session = $this->session($context);
        $session->draft->setAmount('100.00', 'EUR');

        self::assertSame([
            '%{source_currency}' => 'EUR',
            '%{target_currency}' => 'PLN',
            '%{example_rate}' => '0,9234',
        ], $this->ratePromptParameters($context, $session));
    }

    public function testSameCurrencySkipsRateRequest(): void
    {
        $context = $this->context('PLN');
        $session = $this->session($context);
        $request = $this->createMock(MessageBusDispatcherInterface::class);
        $request->expects(self::never())->method('dispatchCommand');

        $this->action($request)->prepare($context, $session, 113);

        self::assertNull($session->draft->conversionDraft);
    }

    private function action(
        MessageBusDispatcherInterface $request,
        ?LoggerInterface $logger = null,
    ): ExpenseConversionReviewAction {
        return new ExpenseConversionReviewAction(
            $request,
            new ExpenseConversionReviewStateStore(
                new ExpenseDraftService(
                    $this->createMock(ExpenseDraftRepositoryInterface::class),
                    $this->createMock(ExpenseAuthorizationService::class),
                    $this->createMock(ExpenseSaveAttemptRepositoryInterface::class),
                ),
                $this->createMock(ExpenseDraftInteractionStateRepositoryInterface::class),
            ),
            $logger ?? $this->createMock(LoggerInterface::class),
            new ExpenseConversionLookupKeyGenerator(),
        );
    }

    /** @return array<string, string> */
    private function ratePromptParameters(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
    ): array {
        $parameters = [];
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static function (string $key, array $messageParameters = []) use (&$parameters): string {
                if ($key === 'expense.add.review.rate_prompt') {
                    $parameters = $messageParameters;
                }

                return $key;
            },
        );
        $presenter = new ExpenseConversionReviewPresenter(
            new ExpenseDraftCallbackData(),
            $translator,
            new MoneyAmountFormatter(),
            null,
            new ExpenseConversionCalculator(),
            new ExpenseDraftSavePolicy(),
        );

        $presenter->ratePrompt($context, $session);

        return $parameters;
    }

    private function context(
        string $reportingCurrency = 'USD',
        ?Family $family = null,
        ?TelegramUserContext $userContext = null,
    ): TelegramFamilyMemberContext {
        $family ??= $this->createFamily($reportingCurrency);
        $userContext ??= new TelegramUserContext(new User(123456), 'en', 123456, 111);

        return new TelegramFamilyMemberContext(
            $userContext,
            FamilySettingsView::fromFamily($family),
        );
    }

    private function createFamily(string $reportingCurrency = 'USD'): Family
    {
        return Family::create(
            'Test family',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString($reportingCurrency),
            ExchangeRateProvider::fromString('nbp'),
        );
    }

    private function session(TelegramFamilyMemberContext $context): ExpenseDraftSession
    {
        $session = ExpenseDraftSession::createNew(
            $context,
            ExpenseDraftStep::REVIEW,
            new DateTimeImmutable('2026-12-07 12:00:00', new DateTimeZone('UTC')),
        );
        $session->draft->setPurchaseDate(new DateTimeImmutable('2026-12-07', new DateTimeZone('UTC')));
        $session->draft->setAmount('100.00', 'PLN');

        return $session;
    }
}
