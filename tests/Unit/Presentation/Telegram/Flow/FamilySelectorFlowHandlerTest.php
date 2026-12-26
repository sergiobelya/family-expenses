<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\ExpenseAuthorizationService;
use App\Expense\Application\ExpenseDraftService;
use App\Expense\Application\Draft\ExpenseDraftRepositoryInterface;
use App\Expense\Domain\Repository\ExpenseSaveAttemptRepositoryInterface;
use App\Family\Application\Query\FamilySummaryView;
use App\Family\Application\Query\FamilySettingsView;
use App\Family\Application\Query\GetUserFamilySummariesQuery;
use App\Family\Application\Query\GetUserFamiliesQuery;
use App\Family\Domain\Entity\Family;
use App\Identity\Application\Command\SwitchActiveFamilyCommand;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\Expense\AddExpenseStepRouter;
use App\Presentation\Telegram\Flow\Expense\ExpenseCardRenderer;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftCallbackData;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftCard;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftEntry;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftScreen;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftInteractionStateRepositoryInterface;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftReplyKeyboardUpdater;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use App\Presentation\Telegram\Flow\FamilySelectorFlowHandler;
use App\Presentation\Telegram\Keyboard\MainMenuKeyboard;
use App\Tests\Support\Telegram\ExpenseSaveScreenFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class FamilySelectorFlowHandlerTest extends TestCase
{
    public function testAddCommandContinuesExpenseFlowAfterFamilySelection(): void
    {
        $family = Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $user = new User(123456);
        $context = new TelegramUserContext($user, 'en', 123456, 111);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $key): string => $key);

        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects(self::once())->method('answerCallbackQuery')->with('family-callback');
        $telegramClient->expects(self::never())->method('deleteMessage');
        $messages = [];
        $telegramClient->method('sendMessage')->willReturnCallback(
            static function ($chatId, $text, $replyMarkup) use (&$messages): array {
                $messages[] = ['text' => $text, 'reply_markup' => $replyMarkup];

                return ['result' => ['message_id' => 40 + count($messages)]];
            },
        );

        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())
            ->method('dispatchCommand')
            ->with(self::callback(
                static fn(SwitchActiveFamilyCommand $command): bool => $command->userId->equals($user->getId())
                    && $command->activeFamilyId?->equals($family->getId()) === true,
            ));
        $messageBus->expects(self::exactly(2))
            ->method('dispatchQuery')
            ->willReturnCallback(fn(object $query): array => match (true) {
                $query instanceof GetUserFamilySummariesQuery => [FamilySummaryView::fromFamily($family)],
                $query instanceof GetUserFamiliesQuery => [FamilySettingsView::fromFamily($family)],
                default => [],
            });

        $draftRepository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $draftRepository->method('find')->willReturn(null);
        $draftRepository->expects(self::atLeastOnce())->method('save');
        $draftService = $this->createDraftService($draftRepository);

        $mainMenuKeyboard = new MainMenuKeyboard($translator);
        $expenseDraftEntry = $this->createExpenseDraftEntry(
            $telegramClient,
            $draftService,
            $translator,
        );
        $handler = new FamilySelectorFlowHandler(
            $telegramClient,
            $messageBus,
            $mainMenuKeyboard,
            $translator,
            $draftService,
            $expenseDraftEntry,
        );

        $handler->handle($this->message('/add'), $context);
        $callbackData = $messages[0]['reply_markup']['inline_keyboard'][0][0]['callback_data'];
        self::assertLessThanOrEqual(64, strlen($callbackData));
        $handler->handle($this->callbackUpdate($callbackData), $context);

        self::assertCount(4, $messages);
        self::assertStringContainsString('expense.add.card_header', $messages[2]['text']);
        self::assertSame("\u{2063}", $messages[3]['text']);
        self::assertSame($mainMenuKeyboard->build(true), $messages[3]['reply_markup']);
    }

    public function testContinueActionRemainsContinueAfterFamilySelection(): void
    {
        $family = Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $user = new User(123456);
        $context = new TelegramUserContext($user, 'en', 123456, 111);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $key): string => $key);

        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects(self::once())->method('answerCallbackQuery')->with('family-callback');
        $messages = [];
        $telegramClient->method('sendMessage')->willReturnCallback(
            static function ($chatId, $text, $replyMarkup) use (&$messages): array {
                $messages[] = ['text' => $text, 'reply_markup' => $replyMarkup];

                return ['result' => ['message_id' => 40 + count($messages)]];
            },
        );

        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())
            ->method('dispatchCommand')
            ->with(self::isInstanceOf(SwitchActiveFamilyCommand::class));
        $messageBus->expects(self::exactly(2))
            ->method('dispatchQuery')
            ->willReturnCallback(fn(object $query): array => match (true) {
                $query instanceof GetUserFamilySummariesQuery => [FamilySummaryView::fromFamily($family)],
                $query instanceof GetUserFamiliesQuery => [FamilySettingsView::fromFamily($family)],
                default => [],
            });

        $draftRepository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $draftRepository->method('find')->willReturn(null);
        $draftRepository->expects(self::never())->method('save');
        $draftService = $this->createDraftService($draftRepository);

        $mainMenuKeyboard = new MainMenuKeyboard($translator);
        $expenseDraftEntry = $this->createExpenseDraftEntry(
            $telegramClient,
            $draftService,
            $translator,
        );
        $handler = new FamilySelectorFlowHandler(
            $telegramClient,
            $messageBus,
            $mainMenuKeyboard,
            $translator,
            $draftService,
            $expenseDraftEntry,
        );

        $handler->handle($this->message('main_menu.continue_expense_reply'), $context);
        $callbackData = $messages[0]['reply_markup']['inline_keyboard'][0][0]['callback_data'];
        self::assertLessThanOrEqual(64, strlen($callbackData));
        $handler->handle($this->callbackUpdate($callbackData), $context);

        self::assertCount(4, $messages);
        self::assertStringContainsString('expense.add.expired.message', $messages[2]['text']);
        self::assertSame('expense.add.keyboard.draft_ended', $messages[3]['text']);
        self::assertSame($mainMenuKeyboard->build(), $messages[3]['reply_markup']);
    }

    private function message(string $text): TelegramUpdate
    {
        return TelegramUpdate::fromArray([
            'update_id' => 1,
            'message' => ['message_id' => 10, 'chat' => ['id' => 111], 'text' => $text],
        ]);
    }

    private function createExpenseDraftEntry(
        TelegramApiClientInterface $telegramClient,
        ExpenseDraftService $draftService,
        TranslatorInterface $translator,
    ): ExpenseDraftEntry {
        $callbackData = new ExpenseDraftCallbackData();
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $screen = new ExpenseDraftScreen(
            new ExpenseCardRenderer($telegramClient, $translator, new MoneyAmountFormatter()),
            $callbackData,
            $telegramClient,
            $translator,
            $messageBus,
            new MoneyAmountFormatter(),
        );
        $stepRouter = new AddExpenseStepRouter([]);
        $interactionRepository = $this->createMock(ExpenseDraftInteractionStateRepositoryInterface::class);
        $saveScreen = ExpenseSaveScreenFactory::create($screen, $telegramClient, $translator);
        $draftCard = new ExpenseDraftCard($screen, $stepRouter, $draftService, $interactionRepository, $saveScreen);

        return new ExpenseDraftEntry(
            $draftService,
            $messageBus,
            $interactionRepository,
            $screen,
            $draftCard,
            $saveScreen,
            new ExpenseDraftReplyKeyboardUpdater(
                $telegramClient,
                new MainMenuKeyboard($translator),
                $translator,
            ),
        );
    }

    private function createDraftService(ExpenseDraftRepositoryInterface $draftRepository): ExpenseDraftService
    {
        return new ExpenseDraftService(
            $draftRepository,
            $this->createMock(ExpenseAuthorizationService::class),
            $this->createMock(ExpenseSaveAttemptRepositoryInterface::class),
        );
    }

    private function callbackUpdate(string $data): TelegramUpdate
    {
        return TelegramUpdate::fromArray([
            'update_id' => 2,
            'callback_query' => [
                'id' => 'family-callback',
                'data' => $data,
                'message' => ['message_id' => 41, 'chat' => ['id' => 111]],
            ],
        ]);
    }
}
