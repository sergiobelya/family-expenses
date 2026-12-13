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
use App\Expense\Application\Validation\ExpenseDraftAllocationValidator;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;
use App\Expense\Domain\Allocation\ExpenseAllocationTotalsCalculator;
use App\Expense\Domain\Allocation\ExpenseAllocationValidator;
use App\Family\Domain\Entity\Family;
use App\Family\Application\Query\FamilySettingsView;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\ExceptionMapper\CoreExceptionMapper;
use App\Presentation\Telegram\Flow\Expense\AmountParser;
use App\Presentation\Telegram\Flow\Expense\ExpenseAmountScreen;
use App\Presentation\Telegram\Flow\Expense\ExpenseCardRenderer;
use App\Presentation\Telegram\Flow\Expense\ExpenseCategoryCreationInterface;
use App\Presentation\Telegram\Flow\Expense\ExpenseCategoryPickerKeyboard;
use App\Presentation\Telegram\Flow\Expense\ExpenseCategoryPickerPresentation;
use App\Presentation\Telegram\Flow\Expense\ExpenseCategoryPickerScreen;
use App\Presentation\Telegram\Flow\Expense\ExpenseCategorySelectionStep;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftCallbackData;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftScreen;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftSession;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftStep;
use App\Presentation\Telegram\Flow\Expense\ExpenseSplitAllocationValidation;
use App\Presentation\Telegram\Flow\Expense\ExpenseSplitCalculator;
use App\Presentation\Telegram\Flow\Expense\ExpenseSplitEditorCallbackHandler;
use App\Presentation\Telegram\Flow\Expense\ExpenseSplitEditorCallbackRouter;
use App\Presentation\Telegram\Flow\Expense\ExpenseSplitEditorInputHandler;
use App\Presentation\Telegram\Flow\Expense\ExpenseSplitEditorScreen;
use App\Presentation\Telegram\Flow\Expense\ExpenseSplitEditorStep;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

#[CoversClass(ExpenseCategorySelectionStep::class)]
#[CoversClass(ExpenseSplitEditorStep::class)]
final class ExpenseCategoryAndSplitStepTest extends TestCase
{
    public function testSelectingCategoryAssignsFullAmountAndContinuesToReview(): void
    {
        $context = $this->createContext();
        $category = Category::create($context->activeFamily->familyId, 'Food', $context->user->getId());
        $dispatcher = $this->dispatcher([$category]);
        $draft = $this->createDraft($context, ExpenseDraftStep::CATEGORY);
        $draft->draft->setAmount('25.5', 'PLN');
        $callbackData = new ExpenseDraftCallbackData();
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->willReturn(true);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturn(51);
        $step = $this->createCategoryStep($telegram, $dispatcher, $callbackData);

        $step->handle($this->callbackUpdate($callbackData->forCategory($draft, $category->getId())), $context, $draft);

        self::assertSame(ExpenseDraftStep::REVIEW, $draft->interaction->currentStep);
        self::assertCount(1, $draft->draft->categoryAllocations);
        self::assertTrue($category->getId()->equals($draft->draft->categoryAllocations[0]->categoryId));
        self::assertSame('25.5', $draft->draft->categoryAllocations[0]->amount);
        self::assertTrue($draft->draft->categoryCustomized);
    }

    public function testAddRemainingCreatesExactSplitRowAndDoneAdvancesToReview(): void
    {
        $context = $this->createContext();
        $category = Category::create($context->activeFamily->familyId, 'Food', $context->user->getId());
        $dispatcher = $this->dispatcher([$category]);
        $draft = $this->createDraft($context, ExpenseDraftStep::SPLIT);
        $draft->draft->setAmount('25.50', 'PLN');
        $callbackData = new ExpenseDraftCallbackData();
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::exactly(3))->method('answerCallbackQuery')->willReturn(true);
        $telegram->expects(self::exactly(3))->method('editMessageOrReplace')->willReturn(51);
        $step = $this->createSplitStep($telegram, $dispatcher, $callbackData);

        $step->handle(
            $this->callbackUpdate($callbackData->forDraftSession($draft, CallbackActions::EXPENSE_SPLIT_ADD_REMAINING_ACTION)),
            $context,
            $draft,
        );
        self::assertSame(ExpenseDraftStep::SPLIT_PICK_CATEGORY, $draft->interaction->currentStep);
        self::assertTrue($draft->interaction->categoryFlow->useRemaining);

        $step->handle($this->callbackUpdate($callbackData->forCategory($draft, $category->getId())), $context, $draft);

        self::assertSame(ExpenseDraftStep::SPLIT, $draft->interaction->currentStep);
        self::assertCount(1, $draft->draft->categoryAllocations);
        self::assertTrue($category->getId()->equals($draft->draft->categoryAllocations[0]->categoryId));
        self::assertSame('25.5', $draft->draft->categoryAllocations[0]->amount);

        $step->handle(
            $this->callbackUpdate($callbackData->forDraftSession($draft, CallbackActions::EXPENSE_SPLIT_DONE_ACTION)),
            $context,
            $draft,
        );

        self::assertSame(ExpenseDraftStep::REVIEW, $draft->interaction->currentStep);
    }

    public function testSplitEditorPlacesEachActionOnItsOwnKeyboardRow(): void
    {
        $context = $this->createContext();
        $keyboard = null;
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('editMessageOrReplace')
            ->willReturnCallback(static function (
                int|string $chatId,
                int $messageId,
                string $text,
                array $replyMarkup,
                string $replacedText,
            ) use (&$keyboard): int {
                $keyboard = $replyMarkup;

                return $messageId;
            });
        [, , , $splitScreen] = $this->screens($telegram, $this->dispatcher([]), new ExpenseDraftCallbackData());
        $draft = $this->createDraft($context, ExpenseDraftStep::SPLIT);
        $draft->draft->setAmount('25.50', 'PLN');

        $splitScreen->renderEditor($context, $draft, 51);

        self::assertNotNull($keyboard);
        self::assertSame([1, 1, 1, 1, 1], array_map('count', $keyboard['inline_keyboard']));
    }

    public function testEditingSplitRowShowsRemainingExcludingThatRow(): void
    {
        $context = $this->createContext();
        $categories = [
            Category::create($context->activeFamily->familyId, 'Food', $context->user->getId()),
            Category::create($context->activeFamily->familyId, 'Home', $context->user->getId()),
        ];
        $dispatcher = $this->dispatcher($categories);
        $draft = $this->createDraft($context, ExpenseDraftStep::SPLIT);
        $draft->draft->setAmount('100', 'PLN');
        $draft->draft->setCategoryAllocations([
            new ExpenseAllocationData($categories[0]->getId(), '40'),
            new ExpenseAllocationData($categories[1]->getId(), '60'),
        ]);
        $callbackData = new ExpenseDraftCallbackData();
        $text = '';
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->willReturn(true);
        $telegram->expects(self::once())
            ->method('editMessageOrReplace')
            ->willReturnCallback(static function (
                int|string $chatId,
                int $messageId,
                string $cardText,
                array $replyMarkup,
                string $replacedText,
            ) use (&$text): int {
                $text = $cardText;

                return $messageId;
            });
        $step = $this->createSplitStep($telegram, $dispatcher, $callbackData);

        $step->handle(
            $this->callbackUpdate($callbackData->forDraftSession(
                $draft,
                CallbackActions::EXPENSE_SPLIT_EDIT_ACTION_PREFIX . '0',
            )),
            $context,
            $draft,
        );

        self::assertSame(ExpenseDraftStep::SPLIT_AMOUNT, $draft->interaction->currentStep);
        self::assertSame(0, $draft->interaction->categoryFlow->targetRow);
        self::assertStringContainsString('Remaining: 40', $text);
    }

    private function createCategoryStep(
        TelegramApiClientInterface $telegram,
        MessageBusDispatcherInterface $dispatcher,
        ExpenseDraftCallbackData $callbackData,
    ): ExpenseCategorySelectionStep {
        [$draftScreen, $amountScreen, $pickerScreen, $splitScreen] = $this->screens(
            $telegram,
            $dispatcher,
            $callbackData,
        );

        return new ExpenseCategorySelectionStep(
            $pickerScreen,
            $splitScreen,
            $amountScreen,
            $this->createMock(ExpenseCategoryCreationInterface::class),
            $draftScreen,
            $callbackData,
            $telegram,
        );
    }

    private function createSplitStep(
        TelegramApiClientInterface $telegram,
        MessageBusDispatcherInterface $dispatcher,
        ExpenseDraftCallbackData $callbackData,
    ): ExpenseSplitEditorStep {
        [$draftScreen, , $pickerScreen, $splitScreen, $amountParser] = $this->screens(
            $telegram,
            $dispatcher,
            $callbackData,
        );
        $calculator = new ExpenseSplitCalculator(new ExpenseAllocationTotalsCalculator());
        $callbackHandler = new ExpenseSplitEditorCallbackHandler(
            $splitScreen,
            $this->createMock(ExpenseCategoryCreationInterface::class),
            $draftScreen,
            $calculator,
            new ExpenseSplitAllocationValidation(
                $draftScreen,
                $calculator,
                new ExpenseDraftAllocationValidator(new ExpenseAllocationValidator()),
                new ExpenseAllocationCountValidator(),
                new CoreExceptionMapper(),
            ),
            $telegram,
            $this->translator('en'),
        );
        $router = new ExpenseSplitEditorCallbackRouter(
            $callbackHandler,
            $callbackData,
            $calculator,
            $telegram,
            $this->translator('en'),
        );
        $inputHandler = new ExpenseSplitEditorInputHandler(
            $amountParser,
            new CoreExceptionMapper(),
            $callbackHandler,
            $splitScreen,
            $calculator,
            $this->translator('en'),
        );

        return new ExpenseSplitEditorStep($router, $inputHandler, $splitScreen, $draftScreen);
    }

    /** @return array{ExpenseDraftScreen, ExpenseAmountScreen, ExpenseCategoryPickerScreen, ExpenseSplitEditorScreen, AmountParser} */
    private function screens(
        TelegramApiClientInterface $telegram,
        MessageBusDispatcherInterface $dispatcher,
        ExpenseDraftCallbackData $callbackData,
    ): array {
        $translator = $this->translator('en');
        $amountParser = new AmountParser(new ExpenseAmountValidator());
        $formatter = new MoneyAmountFormatter();
        $renderer = new ExpenseCardRenderer($telegram, $translator, $formatter);
        $draftScreen = new ExpenseDraftScreen($renderer, $callbackData, $telegram, $translator, $dispatcher, $formatter);
        $amountScreen = new ExpenseAmountScreen(
            $renderer,
            $callbackData,
            $dispatcher,
            new CurrencyCatalog(),
            $formatter,
            $amountParser,
            $translator,
        );
        $presentation = new ExpenseCategoryPickerPresentation(
            new ExpenseCategoryPickerKeyboard($callbackData, $translator),
            $draftScreen,
            $formatter,
            $translator,
        );
        $pickerScreen = new ExpenseCategoryPickerScreen($dispatcher, $presentation, $draftScreen);
        $splitScreen = new ExpenseSplitEditorScreen(
            $pickerScreen,
            $draftScreen,
            $callbackData,
            new ExpenseSplitCalculator(new ExpenseAllocationTotalsCalculator()),
            $formatter,
            new ExpenseAllocationCountValidator(),
            $translator,
        );

        return [$draftScreen, $amountScreen, $pickerScreen, $splitScreen, $amountParser];
    }

    /** @param list<Category> $categories */
    private function dispatcher(array $categories): MessageBusDispatcherInterface
    {
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->method('dispatchQuery')->willReturnCallback(
            static fn(object $query): array => $query instanceof ListCategoriesQuery ? $categories : [],
        );

        return $dispatcher;
    }

    private function translator(string $locale): Translator
    {
        $translator = new Translator($locale);
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', dirname(__DIR__, 6) . '/translations/messages.' . $locale . '.yaml', $locale);

        return $translator;
    }

    private function createContext(): TelegramFamilyMemberContext
    {
        $user = User::create(100, 'en');
        $userContext = new TelegramUserContext($user, 'en', 100, 111);
        $family = Family::create(
            'Test family',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('PLN'),
        );

        return new TelegramFamilyMemberContext($userContext, FamilySettingsView::fromFamily($family));
    }

    private function createDraft(TelegramFamilyMemberContext $context, ExpenseDraftStep $step): ExpenseDraftSession
    {
        $draft = ExpenseDraftSession::createNew($context, $step, new DateTimeImmutable());
        $draft->interaction->setCardMessage(51);

        return $draft;
    }

    private function callbackUpdate(string $data): TelegramUpdate
    {
        return new TelegramUpdate(1, 111, 100, null, null, null, 'en', null, null, 'callback', $data, 51);
    }
}
