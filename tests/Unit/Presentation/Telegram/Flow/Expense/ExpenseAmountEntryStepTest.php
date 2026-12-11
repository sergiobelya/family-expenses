<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\Expense;

use App\Catalog\Application\Query\ListCategoriesQuery;
use App\Catalog\Domain\Entity\Category;
use App\Core\Application\CurrencyCatalog;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\Validation\ExpenseAllocationCountValidator;
use App\Expense\Application\Validation\ExpenseAmountValidator;
use App\Expense\Application\Query\GetExpenseCurrenciesByLastPurchaseQuery;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;
use App\Expense\Domain\Allocation\ExpenseAllocationTotalsCalculator;
use App\Family\Application\Query\FamilySettingsView;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\ExceptionMapper\CoreExceptionMapper;
use App\Presentation\Telegram\Flow\Expense\AmountParser;
use App\Presentation\Telegram\Flow\Expense\ExpenseAmountEntryStep;
use App\Presentation\Telegram\Flow\Expense\ExpenseAmountScreen;
use App\Presentation\Telegram\Flow\Expense\ExpenseCardRenderer;
use App\Presentation\Telegram\Flow\Expense\ExpenseCategoryPickerKeyboard;
use App\Presentation\Telegram\Flow\Expense\ExpenseCategoryPickerPresentation;
use App\Presentation\Telegram\Flow\Expense\ExpenseCategoryPickerScreen;
use App\Presentation\Telegram\Flow\Expense\ExpenseCurrencySelectionFlow;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftCallbackData;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftScreen;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftSession;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftStep;
use App\Presentation\Telegram\Flow\Expense\ExpenseSplitCalculator;
use App\Presentation\Telegram\Flow\Expense\ExpenseSplitEditorScreen;
use App\Presentation\Telegram\Flow\Expense\ExpenseStorePickerScreen;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatorInterface;

#[CoversClass(ExpenseAmountEntryStep::class)]
final class ExpenseAmountEntryStepTest extends TestCase
{
    public function testValidAmountIsStoredExactlyAndAdvancesToCategory(): void
    {
        $context = $this->createContext();
        $draft = $this->createDraft($context);
        $markup = null;
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('editMessageOrReplace')
            ->willReturnCallback(static function (
                int|string $chatId,
                int $messageId,
                string $cardText,
                ?array $replyMarkup = null,
            ) use (&$markup): int {
                $markup = $replyMarkup;

                return 51;
            });
        $step = $this->createStep($telegram);

        $step->handle($this->message('00125,50'), $context, $draft);

        self::assertSame('125.5', $draft->draft->amount);
        self::assertSame('PLN', $draft->draft->currency);
        self::assertSame(ExpenseDraftStep::CATEGORY, $draft->interaction->currentStep);
        self::assertSame(51, $draft->interaction->cardMessageId);
        self::assertContains('expense.add.category.create_first', $this->buttonTexts($markup));
    }

    public function testChangingCurrencyPreservesAmountAndBlocksContinueWhenPrecisionConflicts(): void
    {
        $context = $this->createContext();
        $draft = $this->createDraft($context);
        $draft->draft->setAmount('12.5', 'PLN');
        $draft->interaction->setStep(ExpenseDraftStep::AMOUNT);
        $callbackData = new ExpenseDraftCallbackData();
        $markup = null;
        $text = '';
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->with('callback')->willReturn(true);
        $telegram->expects(self::once())
            ->method('editMessageOrReplace')
            ->willReturnCallback(static function (
                int|string $chatId,
                int $messageId,
                string $cardText,
                ?array $replyMarkup = null,
            ) use (&$markup, &$text): int {
                $markup = $replyMarkup;
                $text = $cardText;

                return $messageId;
            });
        $step = $this->createStep($telegram, $callbackData);
        $callback = $callbackData->forDraftSession(
            $draft,
            CallbackActions::EXPENSE_AMOUNT_CURRENCY_ACTION_PREFIX . 'ISK',
        );

        $step->handle($this->callbackUpdate($callback), $context, $draft);

        self::assertSame('12.5', $draft->draft->amount);
        self::assertSame('ISK', $draft->draft->currency);
        self::assertSame(ExpenseDraftStep::AMOUNT, $draft->interaction->currentStep);
        self::assertStringContainsString('expense.add.currency.precision_conflict', $text);
        self::assertIsArray($markup);
        $buttonTexts = [];
        foreach ($markup['inline_keyboard'] as $row) {
            array_push($buttonTexts, ...array_column($row, 'text'));
        }
        self::assertNotContains('expense.add.amount.continue', $buttonTexts);
    }

    public function testPrecisionConflictEditPromptPreservesAllFractionalDigits(): void
    {
        $context = $this->createContext('uk');
        $draft = $this->createDraft($context);
        $draft->draft->setAmount('12.345', 'ISK');
        $draft->interaction->setStep(ExpenseDraftStep::AMOUNT);
        $text = '';
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('editMessageOrReplace')
            ->willReturnCallback(static function (
                int|string $chatId,
                int $messageId,
                string $cardText,
            ) use (&$text): int {
                $text = $cardText;

                return $messageId;
            });
        $step = $this->createStep($telegram, translator: $this->createTranslator('uk'));

        $step->render($context, $draft, 51);

        self::assertStringContainsString('Поточна сума: 12,345 ISK.', $text);
    }

    public function testAmountCurrencyButtonsMergeRecentCurrenciesWithoutDuplicates(): void
    {
        $context = $this->createContext();
        $draft = $this->createDraft($context);
        $draft->draft->setAmount('125.5', 'CAD');
        $markups = [];
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::exactly(2))->method('editMessageOrReplace')->willReturnCallback(
            static function (int|string $chatId, int $messageId, string $cardText, ?array $replyMarkup = null) use (&$markups): int {
                $markups[] = $replyMarkup;

                return $messageId;
            },
        );
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::exactly(2))
            ->method('dispatchQuery')
            ->with(self::callback(
                static fn(object $query): bool => $query instanceof GetExpenseCurrenciesByLastPurchaseQuery
                    && $query->familyId->equals($context->activeFamily->familyId)
                    && $query->requestedByUserId->equals($context->user->getId()),
            ))
            ->willReturn((new CurrencyCatalog())->forCodes([
                CurrencyCode::fromString('EUR'),
                CurrencyCode::fromString('USD'),
                CurrencyCode::fromString('GBP'),
                CurrencyCode::fromString('UAH'),
            ], 'en'));
        $step = $this->createStep($telegram, dispatcher: $dispatcher);

        $step->render($context, $draft, 51);
        $draft->draft->setAmount('125.5', 'USD');
        $step->render($context, $draft, 51);

        self::assertCount(2, $markups);
        foreach ($markups as $index => $markup) {
            self::assertIsArray($markup);
            $currencyButtons = array_values(array_filter(
                $this->buttonTexts($markup),
                static fn(string $text): bool => preg_match('/[A-Z]{3}$/', $text) === 1,
            ));
            $currencyCodes = array_map(
                static fn(string $text): string => substr($text, -3),
                $currencyButtons,
            );
            self::assertSame(
                $index === 0
                    ? ['EUR', 'USD', 'GBP', 'UAH', 'PLN', 'CAD']
                    : ['EUR', 'USD', 'GBP', 'UAH', 'PLN'],
                $currencyCodes,
            );
            self::assertSame(count($currencyCodes), count(array_unique($currencyCodes)));
        }
    }

    public function testOtherCurrenciesButtonOpensFullCatalogDirectly(): void
    {
        $context = $this->createContext('uk');
        $draft = $this->createDraft($context);
        $callbackData = new ExpenseDraftCallbackData();
        $text = '';
        $markup = null;
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->willReturn(true);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturnCallback(
            static function (int|string $chatId, int $messageId, string $cardText, ?array $replyMarkup = null) use (&$text, &$markup): int {
                $text = $cardText;
                $markup = $replyMarkup;

                return $messageId;
            },
        );
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::never())->method('dispatchQuery');
        $step = $this->createStep($telegram, $callbackData, $this->createTranslator('uk'), $dispatcher);
        $callback = $callbackData->forDraftSession($draft, CallbackActions::EXPENSE_AMOUNT_MORE_CURRENCIES_ACTION);

        $step->handle($this->callbackUpdate($callback), $context, $draft);

        self::assertSame(ExpenseDraftStep::CURRENCY_ALL, $draft->interaction->currentStep);
        self::assertStringContainsString('Оберіть будь-яку підтримувану валюту', $text);
        self::assertContains('↩️ Нещодавні', $this->buttonTexts($markup));
        self::assertNotContains('🌐 Усі валюти', $this->buttonTexts($markup));
        self::assertContains('🔎 Пошук валют', $this->buttonTexts($markup));
    }

    public function testRecentCurrencyListDoesNotShowAllCurrenciesButton(): void
    {
        $context = $this->createContext('uk');
        $draft = $this->createDraft($context);
        $draft->interaction->setStep(ExpenseDraftStep::CURRENCY_LIST, null, 'amount');
        $markup = null;
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturnCallback(
            static function (int|string $chatId, int $messageId, string $cardText, ?array $replyMarkup = null) use (&$markup): int {
                $markup = $replyMarkup;

                return $messageId;
            },
        );
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::once())->method('dispatchQuery')->willReturn(
            (new CurrencyCatalog())->forCodes([CurrencyCode::fromString('EUR')], 'uk'),
        );

        $this->createStep($telegram, translator: $this->createTranslator('uk'), dispatcher: $dispatcher)
            ->render($context, $draft, 51);

        self::assertNotContains('🌐 Усі валюти', $this->buttonTexts($markup));
        self::assertContains('🔎 Пошук валют', $this->buttonTexts($markup));
    }

    public function testAllCurrenciesActionShowsAlphabeticalCatalogAndRecentToggle(): void
    {
        $context = $this->createContext();
        $draft = $this->createDraft($context);
        $draft->interaction->setStep(ExpenseDraftStep::CURRENCY_LIST, null, 'amount');
        $callbackData = new ExpenseDraftCallbackData();
        $markup = null;
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->willReturn(true);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturnCallback(
            static function (int|string $chatId, int $messageId, string $cardText, ?array $replyMarkup = null) use (&$markup): int {
                $markup = $replyMarkup;

                return $messageId;
            },
        );
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::never())->method('dispatchQuery');
        $step = $this->createStep(
            $telegram,
            $callbackData,
            $this->createTranslator('en'),
            $dispatcher,
        );

        $step->handle(
            $this->callbackUpdate($callbackData->forDraftSession($draft, CallbackActions::EXPENSE_CURRENCY_ALL_ACTION)),
            $context,
            $draft,
        );

        $expectedCurrencies = array_slice((new CurrencyCatalog())->all('en'), 0, 12);
        $expectedCodes = array_map(static fn($currency): string => $currency->code, $expectedCurrencies);
        $expectedLabels = array_map(
            static fn($currency): string => $currency->code . ' — ' . $currency->localizedName,
            $expectedCurrencies,
        );
        self::assertSame(ExpenseDraftStep::CURRENCY_ALL, $draft->interaction->currentStep);
        self::assertSame(
            $expectedLabels,
            array_values(array_intersect($this->buttonTexts($markup), $expectedLabels)),
        );
        self::assertContains('↩️ Recently used', $this->buttonTexts($markup));
    }

    public function testCurrencySearchInputUpdatesQueryAndRendersMatchingCurrencies(): void
    {
        $context = $this->createContext();
        $draft = $this->createDraft($context);
        $draft->interaction->setStep(ExpenseDraftStep::CURRENCY_SEARCH, 'currency_search', 'amount');
        $text = '';
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('editMessageOrReplace')
            ->willReturnCallback(static function (
                int|string $chatId,
                int $messageId,
                string $cardText,
            ) use (&$text): int {
                $text = $cardText;

                return $messageId;
            });
        $step = $this->createStep($telegram);

        $step->handle($this->message(' USD '), $context, $draft);

        self::assertSame('USD', $draft->interaction->currencySearchQuery);
        self::assertStringContainsString('expense.add.currency.search.results', $text);
    }

    public function testCurrencySearchInputFromCurrencyListOpensSearchAndRendersMatchingCurrencies(): void
    {
        $context = $this->createContext();
        $draft = $this->createDraft($context);
        $draft->interaction->setStep(ExpenseDraftStep::CURRENCY_LIST, null, 'amount');
        $text = '';
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('editMessageOrReplace')
            ->willReturnCallback(static function (
                int|string $chatId,
                int $messageId,
                string $cardText,
            ) use (&$text): int {
                $text = $cardText;

                return $messageId;
            });
        $step = $this->createStep($telegram);

        $step->handle($this->message('USD'), $context, $draft);

        self::assertSame(ExpenseDraftStep::CURRENCY_SEARCH, $draft->interaction->currentStep);
        self::assertSame('currency_search', $draft->interaction->awaitingInput);
        self::assertSame('USD', $draft->interaction->currencySearchQuery);
        self::assertStringContainsString('expense.add.currency.search.results', $text);
    }

    public function testCategoryPromptFormatsAmountUsingContextLocale(): void
    {
        $context = $this->createContext('uk');
        $category = Category::create($context->activeFamily->familyId, 'Food', $context->user->getId());
        $draft = $this->createDraft($context);
        $text = '';
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('editMessageOrReplace')
            ->willReturnCallback(static function (
                int|string $chatId,
                int $messageId,
                string $cardText,
            ) use (&$text): int {
                $text = $cardText;

                return $messageId;
            });
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static function (string $key, array $parameters = []): string {
            if ($key === 'expense.add.category.prompt') {
                return sprintf('Add %s %s', $parameters['%{amount}'], $parameters['%{currency}']);
            }

            return $key;
        });
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->method('dispatchQuery')->willReturnCallback(
            static fn(object $query): array => $query instanceof ListCategoriesQuery ? [$category] : [],
        );
        $step = $this->createStep($telegram, translator: $translator, dispatcher: $dispatcher);

        $step->handle($this->message('00125,50'), $context, $draft);

        self::assertStringContainsString('Add 125,50 PLN', $text);
    }

    public function testInvalidAmountKeepsAmountStepAndShowsValidationError(): void
    {
        $context = $this->createContext();
        $draft = $this->createDraft($context);
        $text = '';
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('editMessageOrReplace')
            ->willReturnCallback(static function (
                int|string $chatId,
                int $messageId,
                string $cardText,
            ) use (&$text): int {
                $text = $cardText;

                return $messageId;
            });
        $step = $this->createStep($telegram);

        $step->handle($this->message('not a number'), $context, $draft);

        self::assertSame(ExpenseDraftStep::AMOUNT, $draft->interaction->currentStep);
        self::assertNull($draft->draft->amount);
        self::assertStringContainsString('expense.amount.invalid_format', $text);
    }

    public function testChangedAmountUpdatesSingleAllocation(): void
    {
        $context = $this->createContext();
        $category = Category::create($context->activeFamily->familyId, 'Food', $context->user->getId());
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->method('dispatchQuery')->willReturnCallback(
            static fn(object $query): array => $query instanceof ListCategoriesQuery ? [$category] : [],
        );
        $draft = $this->createDraft($context);
        $draft->draft->setAmount('100', 'PLN');
        $draft->draft->setCategoryAllocations([
            new ExpenseAllocationData($category->getId(), '100'),
        ]);
        $draft->interaction->setStep(ExpenseDraftStep::AMOUNT, 'amount', 'review');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturn(51);

        $this->createStep($telegram, dispatcher: $dispatcher)
            ->handle($this->message('125.50'), $context, $draft);

        self::assertSame('125.5', $draft->draft->amount);
        self::assertSame('125.5', $draft->draft->categoryAllocations[0]->amount);
        self::assertSame(ExpenseDraftStep::REVIEW, $draft->interaction->currentStep);
    }

    public function testChangedAmountPreservesMultipleAllocationsAndOpensSplitEditor(): void
    {
        $context = $this->createContext('uk');
        $categories = [
            Category::create($context->activeFamily->familyId, 'Food', $context->user->getId()),
            Category::create($context->activeFamily->familyId, 'Home', $context->user->getId()),
        ];
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->method('dispatchQuery')->willReturnCallback(
            static fn(object $query): array => $query instanceof ListCategoriesQuery ? $categories : [],
        );
        $draft = $this->createDraft($context);
        $draft->draft->setAmount('100', 'PLN');
        $allocations = [
            new ExpenseAllocationData($categories[0]->getId(), '40'),
            new ExpenseAllocationData($categories[1]->getId(), '60'),
        ];
        $draft->draft->setCategoryAllocations($allocations);
        $text = '';
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('editMessageOrReplace')
            ->willReturnCallback(static function (
                int|string $chatId,
                int $messageId,
                string $cardText,
            ) use (&$text): int {
                $text = $cardText;

                return $messageId;
            });

        $this->createStep($telegram, translator: $this->createTranslator('uk'), dispatcher: $dispatcher)
            ->handle($this->message('125.50'), $context, $draft);

        self::assertSame(ExpenseDraftStep::SPLIT, $draft->interaction->currentStep);
        self::assertSame('125.5', $draft->draft->amount);
        self::assertSame($allocations, $draft->draft->categoryAllocations);
        self::assertStringContainsString('Загальну суму змінено на 125,50 PLN', $text);
        self::assertStringContainsString('40,00', $text);
        self::assertStringContainsString('60,00', $text);
    }

    private function createStep(
        TelegramApiClientInterface $telegram,
        ?ExpenseDraftCallbackData $callbackData = null,
        ?TranslatorInterface $translator = null,
        ?MessageBusDispatcherInterface $dispatcher = null,
    ): ExpenseAmountEntryStep {
        if ($translator === null) {
            $translator = $this->createMock(TranslatorInterface::class);
            $translator->method('trans')->willReturnCallback(static fn(string $key): string => $key);
        }
        if ($dispatcher === null) {
            $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
            $dispatcher->method('dispatchQuery')->willReturn([]);
        }
        $callbackData ??= new ExpenseDraftCallbackData();
        $amountParser = new AmountParser(new ExpenseAmountValidator());
        $formatter = new MoneyAmountFormatter();
        $renderer = new ExpenseCardRenderer($telegram, $translator, $formatter);
        $draftScreen = new ExpenseDraftScreen(
            $renderer,
            $callbackData,
            $telegram,
            $translator,
            $dispatcher,
            $formatter,
        );

        $screen = new ExpenseAmountScreen(
            $renderer,
            $callbackData,
            $dispatcher,
            new CurrencyCatalog(),
            $formatter,
            $amountParser,
            $translator,
        );
        $currencySelectionFlow = new ExpenseCurrencySelectionFlow($screen, $formatter, $telegram, $translator);
        $categoryPickerPresentation = new ExpenseCategoryPickerPresentation(
            new ExpenseCategoryPickerKeyboard($callbackData, $translator),
            $draftScreen,
            $formatter,
            $translator,
        );
        $categoryPickerScreen = new ExpenseCategoryPickerScreen($dispatcher, $categoryPickerPresentation, $draftScreen);
        $splitCalculator = new ExpenseSplitCalculator(new ExpenseAllocationTotalsCalculator());
        $splitScreen = new ExpenseSplitEditorScreen(
            $categoryPickerScreen,
            $draftScreen,
            $callbackData,
            $splitCalculator,
            $formatter,
            new ExpenseAllocationCountValidator(),
            $translator,
        );

        return new ExpenseAmountEntryStep(
            $amountParser,
            new CoreExceptionMapper(),
            $screen,
            $currencySelectionFlow,
            new ExpenseStorePickerScreen($renderer, $callbackData, $dispatcher, $translator),
            $draftScreen,
            $callbackData,
            $telegram,
            $translator,
            $categoryPickerScreen,
            $splitScreen,
            $formatter,
        );
    }

    private function createTranslator(string $locale): Translator
    {
        $translator = new Translator($locale);
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', dirname(__DIR__, 6) . '/translations/messages.' . $locale . '.yaml', $locale);

        return $translator;
    }

    /**
     * @param array<string, mixed>|null $markup
     * @return list<string>
     */
    private function buttonTexts(?array $markup): array
    {
        $texts = [];
        foreach ($markup['inline_keyboard'] ?? [] as $row) {
            array_push($texts, ...array_column($row, 'text'));
        }

        return $texts;
    }

    private function createContext(string $language = 'en'): TelegramFamilyMemberContext
    {
        $user = User::create(100, $language);
        $userContext = new TelegramUserContext($user, $language, 100, 111);
        $family = Family::create(
            'Test family',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('PLN'),
        );

        return new TelegramFamilyMemberContext($userContext, FamilySettingsView::fromFamily($family));
    }

    private function createDraft(TelegramFamilyMemberContext $context): ExpenseDraftSession
    {
        $draft = ExpenseDraftSession::createNew($context, ExpenseDraftStep::AMOUNT, new DateTimeImmutable());
        $draft->interaction->setStep(ExpenseDraftStep::AMOUNT, 'amount');
        $draft->interaction->setCardMessage(51);

        return $draft;
    }

    private function message(string $text): TelegramUpdate
    {
        return new TelegramUpdate(1, 111, 100, null, null, null, 'en', 52, $text, null, null, null);
    }

    private function callbackUpdate(string $data): TelegramUpdate
    {
        return new TelegramUpdate(2, 111, 100, null, null, null, 'en', null, null, 'callback', $data, 51);
    }
}
