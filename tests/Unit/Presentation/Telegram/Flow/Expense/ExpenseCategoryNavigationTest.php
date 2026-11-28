<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\Expense;

use App\Catalog\Application\Query\ListCategoriesQuery;
use App\Catalog\Application\Query\SearchCategoriesQuery;
use App\Catalog\Domain\Entity\Category;
use App\Core\Application\CurrencyCatalog;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\Validation\ExpenseAmountValidator;
use App\Expense\Domain\ExpenseAllocationTotalsCalculator;
use App\Expense\Domain\ExpenseAllocationValidator;
use App\Expense\Domain\ExpenseDraft;
use App\Expense\Domain\ExpenseDraftAllocation;
use App\Expense\Domain\ExpenseDraftStep;
use App\Family\Domain\Entity\Family;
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
use App\Presentation\Telegram\Flow\Expense\ExpenseCategoryPickerPresentation;
use App\Presentation\Telegram\Flow\Expense\ExpenseCategoryPickerScreen;
use App\Presentation\Telegram\Flow\Expense\ExpenseCategorySelectionStep;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftCallbackData;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftScreen;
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
final class ExpenseCategoryNavigationTest extends TestCase
{
    public function testBackFromSplitCategoryPickerReturnsToReviewWhenEditing(): void
    {
        $context = $this->createContext();
        $category = Category::create($context->activeFamily->getId(), 'Food', $context->user->getId());
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::exactly(3))->method('answerCallbackQuery')->willReturn(true);
        $telegram->expects(self::exactly(3))->method('editMessageText')->willReturn(['ok' => true]);
        [$categoryStep, $splitStep, $callbackData] = $this->steps($telegram, [$category]);
        $draft = $this->createDraft($context);
        $draft->setAmount('25.50', 'PLN');
        $draft->setStep(ExpenseDraftStep::CATEGORY, null, ExpenseDraftStep::REVIEW->value);

        $categoryStep->handle(
            $this->callbackUpdate($callbackData->forDraft($draft, CallbackActions::EXPENSE_CATEGORY_SPLIT_ACTION)),
            $context,
            $draft
        );
        $splitStep->handle(
            $this->callbackUpdate($callbackData->forDraft($draft, CallbackActions::EXPENSE_SPLIT_BACK_ACTION)),
            $context,
            $draft
        );
        $categoryStep->handle(
            $this->callbackUpdate($callbackData->forDraft($draft, CallbackActions::EXPENSE_CATEGORY_BACK_ACTION)),
            $context,
            $draft
        );

        self::assertSame(ExpenseDraftStep::REVIEW, $draft->currentStep);
    }

    public function testSplitRowButtonUsesUnescapedCategoryName(): void
    {
        $context = $this->createContext();
        $category = Category::create($context->activeFamily->getId(), 'R&D', $context->user->getId());
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $keyboard = null;
        $telegram->expects(self::once())
            ->method('editMessageText')
            ->willReturnCallback(static function (
                int|string $chatId,
                int $messageId,
                string $text,
                ?array $replyMarkup
            ) use (&$keyboard): array {
                $keyboard = $replyMarkup;

                return ['ok' => true];
            });
        [, $splitStep] = $this->steps($telegram, [$category]);
        $draft = $this->createDraft($context);
        $draft->setAmount('25.50', 'PLN');
        $draft->setCategoryAllocations([new ExpenseDraftAllocation($category->getId(), '25.50')]);
        $draft->setStep(ExpenseDraftStep::SPLIT);

        $splitStep->render($context, $draft, $draft->cardMessageId);

        self::assertNotNull($keyboard);
        self::assertStringContainsString('R&D', json_encode($keyboard, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('R&amp;D', json_encode($keyboard, JSON_THROW_ON_ERROR));
    }

    public function testCategorySearchResultsCanBePaged(): void
    {
        $context = $this->createContext();
        $categories = [];
        for ($index = 1; $index <= 9; $index++) {
            $categories[] = Category::create(
                $context->activeFamily->getId(),
                'Category ' . $index,
                $context->user->getId()
            );
        }
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->willReturn(true);
        $keyboard = null;
        $telegram->expects(self::exactly(2))
            ->method('editMessageText')
            ->willReturnCallback(static function (
                int|string $chatId,
                int $messageId,
                string $text,
                ?array $replyMarkup
            ) use (&$keyboard): array {
                $keyboard = $replyMarkup;

                return ['ok' => true];
            });
        [$categoryStep, , $callbackData] = $this->steps($telegram, $categories);
        $draft = $this->createDraft($context);
        $draft->setStep(ExpenseDraftStep::CATEGORY_SEARCH, 'category_search');

        $categoryStep->handle(
            new TelegramUpdate(2, 111, 100, null, null, null, 'en', 52, 'category', null, null, null),
            $context,
            $draft
        );
        $categoryStep->handle(
            $this->callbackUpdate($callbackData->forDraft(
                $draft,
                CallbackActions::EXPENSE_CATEGORY_PAGE_ACTION_PREFIX . '1'
            )),
            $context,
            $draft
        );

        self::assertSame(1, $draft->categoryFlow->page);
        self::assertNotNull($keyboard);
        self::assertStringContainsString('Category 9', json_encode($keyboard, JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<Category> $categories
     * @return array{ExpenseCategorySelectionStep, ExpenseSplitEditorStep, ExpenseDraftCallbackData}
     */
    private function steps(TelegramApiClientInterface $telegram, array $categories): array
    {
        $translator = $this->translator();
        $callbackData = new ExpenseDraftCallbackData();
        $dispatcher = $this->dispatcher($categories);
        $formatter = new MoneyAmountFormatter();
        $renderer = new ExpenseCardRenderer($telegram, $translator, $formatter);
        $draftScreen = new ExpenseDraftScreen($renderer, $callbackData, $telegram, $translator, $dispatcher, $formatter);
        $amountParser = new AmountParser(new ExpenseAmountValidator());
        $amountScreen = new ExpenseAmountScreen(
            $renderer,
            $callbackData,
            $dispatcher,
            new CurrencyCatalog(),
            $formatter,
            $amountParser,
            $translator
        );
        $pickerScreen = new ExpenseCategoryPickerScreen(
            $dispatcher,
            new ExpenseCategoryPickerPresentation($callbackData, $draftScreen, $formatter, $translator),
            $draftScreen
        );
        $calculator = new ExpenseSplitCalculator(new ExpenseAllocationTotalsCalculator());
        $splitScreen = new ExpenseSplitEditorScreen(
            $pickerScreen,
            $draftScreen,
            $callbackData,
            $calculator,
            $formatter,
            $translator
        );
        $categoryStep = new ExpenseCategorySelectionStep(
            $pickerScreen,
            $splitScreen,
            $amountScreen,
            $this->createMock(ExpenseCategoryCreationInterface::class),
            $draftScreen,
            $callbackData,
            $telegram
        );
        $callbackHandler = new ExpenseSplitEditorCallbackHandler(
            $splitScreen,
            $this->createMock(ExpenseCategoryCreationInterface::class),
            $draftScreen,
            $calculator,
            new ExpenseSplitAllocationValidation(
                $draftScreen,
                $calculator,
                new ExpenseAllocationValidator(),
                new CoreExceptionMapper()
            ),
            $telegram,
            $translator
        );
        $splitStep = new ExpenseSplitEditorStep(
            new ExpenseSplitEditorCallbackRouter($callbackHandler, $callbackData, $calculator, $telegram, $translator),
            new ExpenseSplitEditorInputHandler($amountParser, new CoreExceptionMapper(), $callbackHandler, $splitScreen, $calculator, $translator),
            $splitScreen,
            $draftScreen
        );

        return [$categoryStep, $splitStep, $callbackData];
    }

    /**
     * @param list<Category> $categories
     */
    private function dispatcher(array $categories): MessageBusDispatcherInterface
    {
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->method('dispatchQuery')->willReturnCallback(
            static fn (object $query): array => $query instanceof ListCategoriesQuery || $query instanceof SearchCategoriesQuery
                ? $categories
                : []
        );

        return $dispatcher;
    }

    private function createContext(): TelegramFamilyMemberContext
    {
        $user = User::create(100, 'en');
        $userContext = new TelegramUserContext($user, 'en', 100, 111);
        $family = Family::create(
            'Test family',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('PLN')
        );

        return new TelegramFamilyMemberContext($userContext, $family);
    }

    private function createDraft(TelegramFamilyMemberContext $context): ExpenseDraft
    {
        $draft = ExpenseDraft::createNew(
            $context->user->getId(),
            $context->activeFamily->getId(),
            $context->telegramUserId,
            $context->chatId,
            new DateTimeImmutable()
        );
        $draft->setCardMessage(51);

        return $draft;
    }

    private function callbackUpdate(string $data): TelegramUpdate
    {
        return new TelegramUpdate(1, 111, 100, null, null, null, 'en', null, null, 'callback', $data, 51);
    }

    private function translator(): Translator
    {
        $translator = new Translator('en');
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', dirname(__DIR__, 6) . '/translations/messages.en.yaml', 'en');

        return $translator;
    }
}
