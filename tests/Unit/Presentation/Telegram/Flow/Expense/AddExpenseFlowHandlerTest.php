<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Catalog\Application\Query\GetStoreQuery;
use App\Catalog\Domain\Entity\Store;
use App\Catalog\Domain\ValueObject\StoreName;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Expense\Application\Draft\ExpenseDraft;
use App\Expense\Application\Draft\ExpenseDraftRepositoryInterface;
use App\Expense\Application\Draft\ExpenseDraftStatus;
use App\Expense\Application\ExpenseAuthorizationService;
use App\Expense\Application\ExpenseDraftService;
use App\Expense\Application\Query\GetExpenseStoreQuery;
use App\Expense\Application\Conversion\ExpenseConversionCalculator;
use App\Expense\Application\Conversion\ExpenseConversionLookupKeyGenerator;
use App\Currency\Application\RateResolution\ExchangeRateResolution;
use App\Currency\Application\RateResolution\ExchangeRateResolutionRequestInterface;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;
use App\Expense\Domain\Entity\ExpenseStore;
use App\Expense\Domain\Entity\ExpenseSaveAttempt;
use App\Expense\Domain\Repository\ExpenseSaveAttemptRepositoryInterface;
use App\Expense\Domain\ValueObject\ExpenseSaveAttemptId;
use App\Family\Application\Query\FamilySettingsView;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\Expense\AddExpenseFlowHandler;
use App\Presentation\Telegram\Flow\Expense\AddExpenseStepInterface;
use App\Presentation\Telegram\Flow\Expense\AddExpenseStepRouter;
use App\Presentation\Telegram\Flow\Expense\ExpenseCardRenderer;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftCallbackData;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftCallbackHandler;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftCancelAction;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftCard;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftEntry;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftInteractionState;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftInteractionStateRepositoryInterface;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftReplyKeyboardUpdater;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftScreen;
use App\Presentation\Telegram\Flow\Expense\ExpenseConversionReviewAction;
use App\Presentation\Telegram\Flow\Expense\ExpenseConversionReviewStateStore;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftSession;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftStep;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryDetailsOpenerInterface;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use App\Presentation\Telegram\Keyboard\MainMenuKeyboard;
use App\Tests\Support\Telegram\ExpenseSaveScreenFactory;
use PHPUnit\Framework\TestCase;
use DateTimeImmutable;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AddExpenseFlowHandlerTest extends TestCase
{
    public function testContinueAfterCreatedStoreWasDeletedKeepsDraftAtStoreSelection(): void
    {
        $context = $this->createContext();
        $draft = ExpenseDraftSession::createNew($context);
        $storeId = StoreId::generate();
        $categoryId = CategoryId::generate();
        $draft->interaction->setStep(ExpenseDraftStep::STORE, null, 'store');
        $draft->interaction->setPendingCreatedStore($storeId, $categoryId);
        $draft->interaction->setCardMessage(40);
        $draft->draft->setStatus(ExpenseDraftStatus::PAUSED);
        $draft->interaction->synchronizeWithDraft($draft->draft->updatedAt);

        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($draft->draft);
        $repository->expects(self::atLeastOnce())->method('save');
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())
            ->method('dispatchQuery')
            ->with(self::callback(
                fn(GetStoreQuery $query): bool
                => $query->familyId->equals($context->activeFamily->familyId)
                    && $query->requestedByUserId->equals($context->user->getId())
                    && $query->storeId->equals($storeId),
            ))
            ->willReturn(null);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::exactly(2))
            ->method('sendMessage')
            ->willReturn(['result' => ['message_id' => 42]]);
        $telegram->expects(self::once())
            ->method('editMessageText')
            ->with(111, 40, 'expense.add.card.moved', ['inline_keyboard' => []]);

        $handler = $this->createHandler(
            $repository,
            $telegram,
            $this->createTranslator(),
            messageBus: $messageBus,
            session: $draft,
        );
        $handler->handle($this->message('main_menu.continue_expense'), $context);

        self::assertSame(ExpenseDraftStatus::ACTIVE, $draft->draft->status);
        self::assertNull($draft->draft->storeId);
        self::assertNull($draft->draft->defaultCategoryId);
        self::assertSame(ExpenseDraftStep::STORE, $draft->interaction->currentStep);
        self::assertSame('store', $draft->interaction->returnStep);
        self::assertNull($draft->interaction->pendingCreatedStoreId);
        self::assertNull($draft->interaction->pendingCreatedStoreDefaultCategoryId);
    }

    public function testSupportsAddCommandAndExpenseMenuLabels(): void
    {
        $translator = $this->createTranslator();
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $handler = $this->createHandler($repository, $telegram, $translator);
        $context = $this->createContext();

        self::assertTrue($handler->supports($this->message('/add'), $context));
        self::assertTrue($handler->supports($this->message('main_menu.add_expense'), $context));
        self::assertTrue($handler->supports($this->message('main_menu.continue_expense'), $context));
    }

    public function testTextForAnotherActiveFlowIsNotHandledByExpenseDraft(): void
    {
        $context = $this->createContext();
        $draft = ExpenseDraftSession::createNew($context);
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($draft->draft);
        $handler = $this->createHandler($repository, $this->createMock(TelegramApiClientInterface::class), $this->createTranslator());

        self::assertFalse($handler->supports(
            $this->message('Шевченки'),
            $context,
            new UserInteractionState(123456, 'family_create', 'name'),
        ));
    }

    public function testStartsAndPersistsANewDraftWithFamilyLocalDate(): void
    {
        $context = $this->createContext('Europe/Warsaw');
        $savedDraft = null;
        $savedInteraction = null;
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn(null);
        $repository->expects(self::atLeastOnce())
            ->method('save')
            ->willReturnCallback(static function (ExpenseDraft $draft) use (&$savedDraft): void {
                $savedDraft = $draft;
            });
        $interactionRepository = $this->createMock(ExpenseDraftInteractionStateRepositoryInterface::class);
        $interactionRepository->expects(self::atLeastOnce())
            ->method('saveInteractionState')
            ->willReturnCallback(static function (
                ExpenseDraft $draft,
                ExpenseDraftInteractionState $state,
            ) use (&$savedInteraction): void {
                $savedInteraction = $state;
            });
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $sentMessages = [];
        $telegram->expects(self::exactly(2))
            ->method('sendMessage')
            ->willReturnCallback(static function (
                int|string $chatId,
                string $text,
                ?array $replyMarkup,
            ) use (&$sentMessages): array {
                self::assertSame(111, $chatId);
                $sentMessages[] = ['text' => $text, 'reply_markup' => $replyMarkup];

                return ['result' => ['message_id' => 50 + count($sentMessages)]];
            });
        $telegram->expects(self::never())->method('deleteMessage');

        $translator = $this->createTranslator();
        $handler = $this->createHandler(
            $repository,
            $telegram,
            $translator,
            interactionRepository: $interactionRepository,
        );
        $handler->handle($this->message('/add'), $context);

        self::assertStringContainsString('expense.add.store.prompt', $sentMessages[0]['text']);
        self::assertNull($sentMessages[0]['reply_markup']);
        self::assertSame("\u{2063}", $sentMessages[1]['text']);
        self::assertSame(
            [
                'keyboard' => [['common.main_menu', 'main_menu.continue_expense_reply']],
                'resize_keyboard' => true,
                'is_persistent' => true,
            ],
            $sentMessages[1]['reply_markup'],
        );
        self::assertCount(2, $sentMessages);
        self::assertInstanceOf(ExpenseDraft::class, $savedDraft);
        self::assertNotNull($savedInteraction);
        self::assertNotNull($savedDraft->purchaseDate);
        self::assertSame(ExpenseDraftStatus::ACTIVE, $savedDraft->status);
        self::assertSame(ExpenseDraftStep::STORE, $savedInteraction->currentStep);
        self::assertSame('00:00:00', $savedDraft->purchaseDate->format('H:i:s'));
        self::assertSame('Europe/Warsaw', $savedDraft->purchaseDate->getTimezone()->getName());
        self::assertSame(51, $savedInteraction->cardMessageId);
    }

    public function testStartingAnotherExpenseAfterSavingDoesNotSendDraftStartedNotice(): void
    {
        $context = $this->createContext();
        $savedSession = ExpenseDraftSession::createNew($context);
        $savedSession->draft->setStatus(ExpenseDraftStatus::SAVED);
        $savedSession->interaction->setStep(ExpenseDraftStep::REVIEW);
        $savedSession->interaction->synchronizeWithDraft($savedSession->draft->updatedAt);
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($savedSession->draft);
        $repository->expects(self::atLeastOnce())->method('save');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $sentMessages = [];
        $telegram->expects(self::exactly(2))
            ->method('sendMessage')
            ->willReturnCallback(static function (
                int|string $chatId,
                string $text,
                ?array $replyMarkup,
            ) use (&$sentMessages): array {
                $sentMessages[] = ['text' => $text, 'reply_markup' => $replyMarkup];

                return ['result' => ['message_id' => 50 + count($sentMessages)]];
            });
        $telegram->expects(self::never())->method('deleteMessage');

        $translator = $this->createTranslator();
        $handler = $this->createHandler(
            $repository,
            $telegram,
            $translator,
            session: $savedSession,
        );
        $handler->handle($this->message('main_menu.add_expense'), $context);

        self::assertStringContainsString('expense.add.store.prompt', $sentMessages[0]['text']);
        self::assertSame("\u{2063}", $sentMessages[1]['text']);
        self::assertCount(2, $sentMessages);
    }

    public function testResumingActiveDraftSilentlyRefreshesReplyKeyboard(): void
    {
        $context = $this->createContext();
        $session = ExpenseDraftSession::createNew($context);
        $session->interaction->setStep(ExpenseDraftStep::STORE);
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($session->draft);
        $repository->expects(self::atLeastOnce())->method('save');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $sentMessages = [];
        $telegram->expects(self::exactly(2))
            ->method('sendMessage')
            ->willReturnCallback(static function (
                int|string $chatId,
                string $text,
                ?array $replyMarkup,
            ) use (&$sentMessages): array {
                $sentMessages[] = ['text' => $text, 'reply_markup' => $replyMarkup];

                return ['result' => ['message_id' => 50 + count($sentMessages)]];
            });
        $telegram->expects(self::never())->method('deleteMessage');

        $translator = $this->createTranslator();
        $handler = $this->createHandler(
            $repository,
            $telegram,
            $translator,
            session: $session,
        );
        $handler->handle($this->message('main_menu.continue_expense_reply'), $context);

        self::assertNull($sentMessages[0]['reply_markup']);
        self::assertSame("\u{2063}", $sentMessages[1]['text']);
        self::assertSame((new MainMenuKeyboard($translator))->build(true), $sentMessages[1]['reply_markup']);
    }

    public function testStaleContinueLabelOffersAnExplicitRestart(): void
    {
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn(null);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $messages = [];
        $telegram->expects(self::exactly(2))
            ->method('sendMessage')
            ->willReturnCallback(static function (int|string $chatId, string $text, ?array $replyMarkup) use (&$messages): array {
                $messages[] = ['chat_id' => $chatId, 'text' => $text, 'reply_markup' => $replyMarkup];

                return ['result' => ['message_id' => 51]];
            });

        $translator = $this->createTranslator();
        $handler = $this->createHandler($repository, $telegram, $translator);
        $handler->handle($this->message('main_menu.continue_expense_reply'), $this->createContext());

        self::assertSame('expense.add.expired.message', $messages[0]['text']);
        self::assertIsArray($messages[0]['reply_markup']);
        $buttons = array_merge(...$messages[0]['reply_markup']['inline_keyboard']);
        self::assertSame('expense.add.expired.restart', $buttons[0]['text']);
        self::assertSame('expense.add.expired.close', $buttons[1]['text']);
        self::assertStringStartsWith(CallbackActions::EXPENSE_TOKEN_PREFIX, $buttons[0]['callback_data']);
        self::assertSame('expense.add.keyboard.draft_ended', $messages[1]['text']);
        self::assertSame((new MainMenuKeyboard($translator))->build(), $messages[1]['reply_markup']);
    }

    public function testContinueWithExpiredDraftRemovesItAndShowsExpiredScreen(): void
    {
        $context = $this->createContext();
        $draft = ExpenseDraftSession::createNew($context, now: new \DateTimeImmutable('-2 days'));

        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($draft->draft);
        $repository->expects(self::once())
            ->method('remove')
            ->with($context->user->getId(), $context->activeFamily->familyId);
        $repository->expects(self::never())->method('save');

        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $messages = [];
        $telegram->expects(self::exactly(2))
            ->method('sendMessage')
            ->willReturnCallback(static function (int|string $chatId, string $text, ?array $replyMarkup) use (&$messages): array {
                $messages[] = ['chat_id' => $chatId, 'text' => $text, 'reply_markup' => $replyMarkup];

                return ['result' => ['message_id' => 51]];
            });

        $handler = $this->createHandler($repository, $telegram, $this->createTranslator());
        $handler->handle($this->message('main_menu.continue_expense'), $context);

        self::assertTrue($draft->draft->isExpired());
        self::assertSame('expense.add.expired.message', $messages[0]['text']);
        self::assertIsArray($messages[0]['reply_markup']);
        $buttons = array_merge(...$messages[0]['reply_markup']['inline_keyboard']);
        self::assertSame('expense.add.expired.restart', $buttons[0]['text']);
        self::assertSame('expense.add.expired.close', $buttons[1]['text']);
        self::assertSame('expense.add.keyboard.draft_ended', $messages[1]['text']);
        self::assertSame((new MainMenuKeyboard($this->createTranslator()))->build(), $messages[1]['reply_markup']);
    }

    public function testContinueRecoversMissingInteractionStateToSplitEditor(): void
    {
        $context = $this->createContext();
        $draft = ExpenseDraft::createNew(
            $context->user->getId(),
            $context->activeFamily->familyId,
            new \DateTimeImmutable(),
        );
        $categoryId = CategoryId::generate();
        $draft->setStore(StoreId::generate());
        $draft->setAmount('12.50', 'PLN');
        $draft->setCategoryAllocations([new ExpenseAllocationData($categoryId, '7.50')]);

        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($draft);
        $repository->expects(self::once())->method('save')->with($draft);
        $interactionRepository = $this->createMock(ExpenseDraftInteractionStateRepositoryInterface::class);
        $interactionRepository->method('findInteractionState')->willReturn(null);
        $recoveredState = null;
        $interactionRepository->expects(self::atLeastOnce())
            ->method('saveInteractionState')
            ->willReturnCallback(static function (ExpenseDraft $draft, ExpenseDraftInteractionState $state) use (&$recoveredState): void {
                $recoveredState = $state;
            });
        $step = $this->createMock(AddExpenseStepInterface::class);
        $step->expects(self::once())
            ->method('supports')
            ->with(self::callback(static fn(ExpenseDraftSession $session): bool => $session->interaction->currentStep === ExpenseDraftStep::SPLIT))
            ->willReturn(true);
        $step->expects(self::once())
            ->method('render')
            ->willReturnCallback(static function (
                $context,
                ExpenseDraftSession $session,
                $messageId,
                $errorKey = null,
            ): int {
                self::assertSame(ExpenseDraftStep::SPLIT, $session->interaction->currentStep);

                return 51;
            });
        $handler = $this->createHandler(
            $repository,
            $this->createMock(TelegramApiClientInterface::class),
            $this->createTranslator(),
            [$step],
            interactionRepository: $interactionRepository,
        );

        $handler->handle($this->message('main_menu.continue_expense'), $context);

        self::assertNotNull($recoveredState);
        self::assertSame(ExpenseDraftStep::SPLIT, $recoveredState->currentStep);
    }

    public function testContinueWithTerminalDraftOffersRestartInsteadOfCreatingANewDraft(): void
    {
        foreach ([ExpenseDraftStatus::SAVED, ExpenseDraftStatus::DISCARDED] as $status) {
            $context = $this->createContext();
            $draft = ExpenseDraftSession::createNew($context);
            $draft->draft->setStatus($status);

            $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
            $repository->method('find')->willReturn($draft->draft);
            $repository->expects(self::never())->method('save');

            $telegram = $this->createMock(TelegramApiClientInterface::class);
            $telegram->expects(self::once())
                ->method('sendMessage')
                ->with(111, 'expense.add.callback.stale', self::isType('array'))
                ->willReturn(['result' => ['message_id' => 51]]);

            $handler = $this->createHandler(
                $repository,
                $telegram,
                $this->createTranslator(),
                session: $draft,
            );
            $handler->handle($this->message('main_menu.continue_expense'), $context);

            self::assertSame($status, $draft->draft->status);
        }
    }

    public function testReconcilingCompletedSaveAttemptRefreshesReplyKeyboardSilently(): void
    {
        $context = $this->createContext();
        $session = ExpenseDraftSession::createNew($context);
        $session->draft->setStatus(ExpenseDraftStatus::SAVE_UNKNOWN);
        $session->interaction->setStep(ExpenseDraftStep::REVIEW);
        $session->interaction->setCardMessage(51);
        $session->interaction->synchronizeWithDraft($session->draft->updatedAt);
        $attempt = ExpenseSaveAttempt::pending(
            ExpenseSaveAttemptId::generate(),
            $context->user->getId(),
            $context->activeFamily->familyId,
            $session->draft->idempotencyKey,
            new DateTimeImmutable(),
        );
        $attempt->markCompleted(ExpenseId::generate(), new DateTimeImmutable());

        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($session->draft);
        $repository->expects(self::once())->method('save')->with($session->draft);
        $attemptRepository = $this->createMock(ExpenseSaveAttemptRepositoryInterface::class);
        $attemptRepository->method('findByIdempotencyKey')->willReturn($attempt);
        $interactionRepository = $this->createMock(ExpenseDraftInteractionStateRepositoryInterface::class);
        $interactionRepository->method('findInteractionState')->willReturn($session->interaction);
        $interactionRepository->expects(self::once())->method('saveInteractionState');
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->method('dispatchQuery')->willReturn([]);

        $translator = $this->createTranslator();
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturn(51);
        $telegram->expects(self::once())
            ->method('sendMessage')
            ->with(111, "\u{2063}", (new MainMenuKeyboard($translator))->build(), 'HTML', true)
            ->willReturn(['result' => ['message_id' => 52]]);
        $telegram->expects(self::never())->method('deleteMessage');

        $handler = $this->createHandler(
            $repository,
            $telegram,
            $translator,
            session: $session,
            interactionRepository: $interactionRepository,
            saveAttemptRepository: $attemptRepository,
            messageBus: $messageBus,
        );
        $handler->handle($this->message('main_menu.continue_expense'), $context);

        self::assertSame(ExpenseDraftStatus::SAVED, $session->draft->status);
    }

    public function testContinuingCommittedSavedDraftRetriesReplyKeyboardRefreshSilently(): void
    {
        $context = $this->createContext();
        $session = ExpenseDraftSession::createNew($context);
        $session->draft->setStatus(ExpenseDraftStatus::SAVED);
        $session->interaction->setStep(ExpenseDraftStep::REVIEW);
        $session->interaction->setCardMessage(51);
        $session->interaction->synchronizeWithDraft($session->draft->updatedAt);
        $attempt = ExpenseSaveAttempt::pending(
            ExpenseSaveAttemptId::generate(),
            $context->user->getId(),
            $context->activeFamily->familyId,
            $session->draft->idempotencyKey,
            new DateTimeImmutable(),
        );
        $attempt->markCompleted(ExpenseId::generate(), new DateTimeImmutable());

        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($session->draft);
        $repository->expects(self::once())->method('save')->with($session->draft);
        $attemptRepository = $this->createMock(ExpenseSaveAttemptRepositoryInterface::class);
        $attemptRepository->method('findByIdempotencyKey')->willReturn($attempt);
        $interactionRepository = $this->createMock(ExpenseDraftInteractionStateRepositoryInterface::class);
        $interactionRepository->method('findInteractionState')->willReturn($session->interaction);
        $interactionRepository->expects(self::once())->method('saveInteractionState');
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->method('dispatchQuery')->willReturn([]);

        $translator = $this->createTranslator();
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturn(51);
        $telegram->expects(self::once())
            ->method('sendMessage')
            ->with(111, "\u{2063}", (new MainMenuKeyboard($translator))->build(), 'HTML', true)
            ->willReturn(['ok' => false]);
        $telegram->expects(self::never())->method('deleteMessage');

        $handler = $this->createHandler(
            $repository,
            $telegram,
            $translator,
            session: $session,
            interactionRepository: $interactionRepository,
            saveAttemptRepository: $attemptRepository,
            messageBus: $messageBus,
        );
        $handler->handle($this->message('main_menu.continue_expense'), $context);
    }

    public function testTerminalDraftRestartButtonExplicitlyStartsANewDraft(): void
    {
        $context = $this->createContext();
        $terminalDraft = ExpenseDraftSession::createNew($context);
        $terminalDraft->draft->setStatus(ExpenseDraftStatus::SAVED);

        $savedDraft = null;
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($terminalDraft->draft);
        $repository->expects(self::atLeastOnce())
            ->method('save')
            ->willReturnCallback(static function (ExpenseDraft $draft) use (&$savedDraft): void {
                $savedDraft = $draft;
            });

        $restartCallback = null;
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $sentMessages = [];
        $telegram->expects(self::exactly(2))
            ->method('sendMessage')
            ->willReturnCallback(static function (
                int|string $chatId,
                string $text,
                ?array $markup,
            ) use (&$restartCallback, &$sentMessages): array {
                self::assertSame(111, $chatId);
                $sentMessages[] = ['text' => $text, 'reply_markup' => $markup];
                if ($text === 'expense.add.callback.stale' && $markup !== null) {
                    $buttons = array_merge(...$markup['inline_keyboard']);
                    $restartCallback = $buttons[0]['callback_data'];
                }

                return ['result' => ['message_id' => 51]];
            });
        $telegram->expects(self::once())
            ->method('answerCallbackQuery')
            ->with('callback-id');
        $telegram->expects(self::once())
            ->method('editMessageOrReplace')
            ->with(
                111,
                51,
                self::stringContains('expense.add.store.prompt'),
                ['inline_keyboard' => []],
                'expense.add.card.moved',
            )
            ->willReturn(51);

        $handler = $this->createHandler(
            $repository,
            $telegram,
            $this->createTranslator(),
            session: $terminalDraft,
        );
        $handler->handle($this->message('main_menu.continue_expense'), $context);
        self::assertNotNull($restartCallback);
        $handler->handle($this->callbackUpdate($restartCallback, 51), $context);

        self::assertCount(2, $sentMessages);
        self::assertSame('expense.add.callback.stale', $sentMessages[0]['text']);
        self::assertSame('expense.add.keyboard.draft_started', $sentMessages[1]['text']);
        self::assertInstanceOf(ExpenseDraft::class, $savedDraft);
        self::assertSame(ExpenseDraftStatus::ACTIVE, $savedDraft->status);
        self::assertNotSame($terminalDraft->draft->idempotencyKey, $savedDraft->idempotencyKey);
    }

    public function testOpenExpenseCallbackUsesCompletedSaveAttemptAndOpensDetails(): void
    {
        $context = $this->createContext();
        $session = ExpenseDraftSession::createNew($context);
        $session->draft->setStatus(ExpenseDraftStatus::SAVED);
        $session->interaction->setStep(ExpenseDraftStep::REVIEW);
        $session->interaction->setCardMessage(51);
        $session->interaction->synchronizeWithDraft($session->draft->updatedAt);
        $expenseId = ExpenseId::generate();
        $attempt = ExpenseSaveAttempt::pending(
            ExpenseSaveAttemptId::generate(),
            $context->user->getId(),
            $context->activeFamily->familyId,
            $session->draft->idempotencyKey,
            new DateTimeImmutable(),
        );
        $attempt->markCompleted($expenseId, new DateTimeImmutable());

        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($session->draft);
        $attemptRepository = $this->createMock(ExpenseSaveAttemptRepositoryInterface::class);
        $attemptRepository->expects(self::once())
            ->method('findByIdempotencyKey')
            ->with($session->draft->idempotencyKey, $context->activeFamily->familyId)
            ->willReturn($attempt);
        $interactionRepository = $this->createMock(ExpenseDraftInteractionStateRepositoryInterface::class);
        $interactionRepository->method('findInteractionState')->willReturn($session->interaction);
        $detailsOpener = $this->createMock(ExpenseHistoryDetailsOpenerInterface::class);
        $detailsOpener->expects(self::once())
            ->method('openSavedExpense')
            ->with($context, $expenseId, 51);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('answerCallbackQuery')
            ->with('callback-id')
            ->willReturn(true);

        $handler = $this->createHandler(
            $repository,
            $telegram,
            $this->createTranslator(),
            session: $session,
            interactionRepository: $interactionRepository,
            saveAttemptRepository: $attemptRepository,
            detailsOpener: $detailsOpener,
        );
        $callbackData = (new ExpenseDraftCallbackData())->forDraftSession(
            $session,
            CallbackActions::EXPENSE_OPEN_EXPENSE,
        );

        $handler->handle($this->callbackUpdate($callbackData, 51), $context);
    }

    public function testContinueResumesPausedDraftAndUsesCurrentStoreDefaultCategory(): void
    {
        $context = $this->createContext();
        $draft = ExpenseDraftSession::createNew($context);
        $draft->interaction->setStep(ExpenseDraftStep::STORE);
        $draft->interaction->setCardMessage(40);
        $draft->draft->setStatus(ExpenseDraftStatus::PAUSED);
        $draft->interaction->synchronizeWithDraft($draft->draft->updatedAt);

        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($draft->draft);
        $repository->expects(self::atLeastOnce())->method('save');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $sentMessages = [];
        $telegram->expects(self::exactly(2))
            ->method('sendMessage')
            ->willReturnCallback(static function (
                int|string $chatId,
                string $text,
                ?array $replyMarkup,
            ) use (&$sentMessages): array {
                $sentMessages[] = ['text' => $text, 'reply_markup' => $replyMarkup];

                return ['result' => ['message_id' => 41 + count($sentMessages)]];
            });
        $telegram->expects(self::once())
            ->method('editMessageText')
            ->with(111, 40, 'expense.add.card.moved', ['inline_keyboard' => []]);
        $telegram->expects(self::never())->method('deleteMessage');

        $handler = $this->createHandler(
            $repository,
            $telegram,
            $this->createTranslator(),
            session: $draft,
        );
        $handler->handle($this->message('main_menu.continue_expense'), $context);

        self::assertSame(ExpenseDraftStatus::ACTIVE, $draft->draft->status);
        self::assertSame(42, $draft->interaction->cardMessageId);
        self::assertStringContainsString('expense.add.store.prompt', $sentMessages[0]['text']);
        self::assertNull($sentMessages[0]['reply_markup']);
        self::assertSame("\u{2063}", $sentMessages[1]['text']);
        self::assertSame((new MainMenuKeyboard($this->createTranslator()))->build(true), $sentMessages[1]['reply_markup']);
    }

    public function testContinueAfterStoreCreationSelectsTheCreatedStoreAndResumesAtAmount(): void
    {
        $context = $this->createContext();
        $draft = ExpenseDraftSession::createNew($context);
        $storeId = StoreId::generate();
        $staleCategoryId = CategoryId::generate();
        $currentCategoryId = CategoryId::generate();
        $draft->interaction->setStep(ExpenseDraftStep::STORE, null, 'store');
        $draft->interaction->setPendingCreatedStore($storeId, $staleCategoryId);
        $draft->interaction->setCardMessage(40);
        $draft->draft->setStatus(ExpenseDraftStatus::PAUSED);
        $draft->interaction->synchronizeWithDraft($draft->draft->updatedAt);

        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($draft->draft);
        $repository->expects(self::atLeastOnce())->method('save');
        $store = Store::create(
            $context->activeFamily->familyId,
            StoreName::fromString('New store'),
            $context->user->getId(),
            $storeId,
        );
        $store->setDefaultCategory($currentCategoryId, $context->user->getId());
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::exactly(2))
            ->method('dispatchQuery')
            ->willReturnCallback(fn(object $query): mixed => match (true) {
                $query instanceof GetStoreQuery => $store,
                $query instanceof GetExpenseStoreQuery => new ExpenseStore($storeId, 'New store', $context->activeFamily->familyId),
                default => null,
            });
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::exactly(2))
            ->method('sendMessage')
            ->willReturn(['result' => ['message_id' => 42]]);
        $telegram->expects(self::once())
            ->method('editMessageText')
            ->with(111, 40, 'expense.add.card.moved', ['inline_keyboard' => []]);

        $handler = $this->createHandler(
            $repository,
            $telegram,
            $this->createTranslator(),
            messageBus: $messageBus,
            session: $draft,
        );
        $handler->handle($this->message('main_menu.continue_expense'), $context);

        self::assertSame(ExpenseDraftStatus::ACTIVE, $draft->draft->status);
        self::assertSame($storeId, $draft->draft->storeId);
        self::assertSame($currentCategoryId, $draft->draft->defaultCategoryId);
        self::assertSame(ExpenseDraftStep::AMOUNT, $draft->interaction->currentStep);
        self::assertSame('amount', $draft->interaction->awaitingInput);
        self::assertNull($draft->interaction->pendingCreatedStoreId);
        self::assertNull($draft->interaction->pendingCreatedStoreDefaultCategoryId);
    }

    public function testContinueReanchorsDraftUsingTheRendererForItsSavedStep(): void
    {
        $context = $this->createContext();
        $draft = ExpenseDraftSession::createNew($context);
        $draft->interaction->setStep(ExpenseDraftStep::AMOUNT);
        $draft->interaction->setCardMessage(40);

        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($draft->draft);
        $repository->expects(self::once())->method('save')->with($draft->draft);

        $step = new class implements AddExpenseStepInterface {
            public bool $rendered = false;

            #[\Override]
            public function supports(ExpenseDraftSession $draftSession): bool
            {
                return $draftSession->interaction->currentStep === ExpenseDraftStep::AMOUNT;
            }

            #[\Override]
            public function handle(TelegramUpdate $update, TelegramFamilyMemberContext $context, ExpenseDraftSession $draftSession): ExpenseDraftSession
            {
                return $draftSession;
            }

            #[\Override]
            public function render(TelegramFamilyMemberContext $context, ExpenseDraftSession $draftSession, ?int $messageId, ?string $errorKey = null): int
            {
                $this->rendered = true;

                return 42;
            }
        };

        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('sendMessage')
            ->with(
                111,
                "\u{2063}",
                (new MainMenuKeyboard($this->createTranslator()))->build(true),
                'HTML',
                true,
            )
            ->willReturn(['result' => ['message_id' => 43]]);
        $telegram->expects(self::once())
            ->method('editMessageText')
            ->with(111, 40, 'expense.add.card.moved', ['inline_keyboard' => []]);

        $handler = $this->createHandler($repository, $telegram, $this->createTranslator(), [$step], $draft);
        $handler->handle($this->message('main_menu.continue_expense'), $context);

        self::assertTrue($step->rendered);
        self::assertSame(42, $draft->interaction->cardMessageId);
    }

    public function testStaleCallbackOnPausedDraftDoesNotShowItAsExpired(): void
    {
        $context = $this->createContext();
        $draft = ExpenseDraftSession::createNew($context);
        $draft->interaction->setStep(ExpenseDraftStep::STORE);
        $draft->interaction->setCardMessage(41);
        $draft->draft->setStatus(ExpenseDraftStatus::PAUSED);

        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($draft->draft);
        $repository->expects(self::never())->method('save');

        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('answerCallbackQuery')
            ->with('callback-id', 'expense.add.callback.stale');
        $telegram->expects(self::never())->method('sendMessage');
        $telegram->expects(self::never())->method('editMessageText');

        $handler = $this->createHandler(
            $repository,
            $telegram,
            $this->createTranslator(),
            session: $draft,
        );
        $handler->handle($this->callbackUpdate('exp:t:wrong-token:0:store'), $context);

        self::assertSame(ExpenseDraftStatus::PAUSED, $draft->draft->status);
    }

    public function testClosingExpiredDraftCardRestoresAddExpenseReplyButton(): void
    {
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn(null);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('answerCallbackQuery')
            ->with('callback-id');
        $telegram->expects(self::once())
            ->method('editMessageOrReplace')
            ->with(
                111,
                41,
                'expense.add.expired.message',
                ['inline_keyboard' => []],
                'expense.add.card.moved',
            )
            ->willReturn(41);

        $translator = $this->createTranslator();
        $telegram->expects(self::once())
            ->method('sendMessage')
            ->with(
                111,
                'expense.add.keyboard.draft_ended',
                (new MainMenuKeyboard($translator))->build(),
            );

        $callbackData = new ExpenseDraftCallbackData();
        $callback = $callbackData->forValues('expired-token', 0, CallbackActions::EXPENSE_EXPIRED_CLOSE_ACTION);
        $handler = $this->createHandler($repository, $telegram, $translator);
        $handler->handle($this->callbackUpdate($callback), $this->createContext());
    }

    public function testStaleCallbackIsAnsweredAndReanchorsTheCurrentDraft(): void
    {
        $context = $this->createContext();
        $draft = ExpenseDraftSession::createNew($context);
        $draft->interaction->setStep(ExpenseDraftStep::STORE);
        $draft->interaction->setCardMessage(41);

        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($draft->draft);
        $repository->expects(self::atLeastOnce())->method('save');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('answerCallbackQuery')
            ->with('callback-id', 'expense.add.callback.stale');
        $telegram->expects(self::once())
            ->method('sendMessage')
            ->with(111, self::stringContains('expense.add.store.prompt'), null)
            ->willReturn(['result' => ['message_id' => 42]]);
        $telegram->expects(self::once())
            ->method('editMessageText')
            ->with(111, 41, 'expense.add.card.moved', ['inline_keyboard' => []]);

        $handler = $this->createHandler(
            $repository,
            $telegram,
            $this->createTranslator(),
            session: $draft,
        );
        $handler->handle($this->callbackUpdate('exp:t:wrong-token:0:store'), $context);

        self::assertSame(42, $draft->interaction->cardMessageId);
    }

    public function testCallbackFromMissingInteractionStateIsInvalidatedDuringRecovery(): void
    {
        $context = $this->createContext();
        $draft = ExpenseDraftSession::createNew($context, ExpenseDraftStep::STORE);
        $oldRevision = $draft->interaction->cardRevision;
        $savedInteraction = null;

        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($draft->draft);
        $repository->expects(self::atLeastOnce())->method('save')->with($draft->draft);

        $interactionRepository = $this->createMock(ExpenseDraftInteractionStateRepositoryInterface::class);
        $interactionRepository->method('findInteractionState')->willReturn(null);
        $interactionRepository->expects(self::atLeastOnce())
            ->method('saveInteractionState')
            ->willReturnCallback(static function (
                ExpenseDraft $draft,
                ExpenseDraftInteractionState $state,
            ) use (&$savedInteraction): void {
                $savedInteraction = $state;
            });

        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('answerCallbackQuery')
            ->with('callback-id', 'expense.add.callback.stale');
        $telegram->expects(self::once())
            ->method('sendMessage')
            ->with(111, self::stringContains('expense.add.store.prompt'), null)
            ->willReturn(['result' => ['message_id' => 42]]);

        $callbackData = new ExpenseDraftCallbackData();
        $callback = $callbackData->forValues(
            $draft->draft->idempotencyKey,
            $oldRevision,
            CallbackActions::EXPENSE_SHOW_CARD_ACTION,
        );
        $handler = $this->createHandler(
            $repository,
            $telegram,
            $this->createTranslator(),
            interactionRepository: $interactionRepository,
        );

        $handler->handle($this->callbackUpdate($callback, 41), $context);

        self::assertNotNull($savedInteraction);
        self::assertGreaterThan($oldRevision, $savedInteraction->cardRevision);
        self::assertSame(42, $savedInteraction->cardMessageId);
        self::assertTrue($savedInteraction->isSynchronizedWithDraft($draft->draft->updatedAt));
    }

    public function testUnexpectedTextGetsShowCardButtonWithoutChangingTheDraft(): void
    {
        $context = $this->createContext();
        $draft = ExpenseDraftSession::createNew($context);
        $draft->interaction->setStep(ExpenseDraftStep::STORE);

        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($draft->draft);
        $repository->expects(self::never())->method('save');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $markup = null;
        $telegram->expects(self::once())
            ->method('sendMessage')
            ->with(111, 'expense.add.input.unexpected', self::callback(static function (?array $keyboard) use (&$markup): bool {
                $markup = $keyboard;
                return is_array($keyboard);
            }));

        $handler = $this->createHandler(
            $repository,
            $telegram,
            $this->createTranslator(),
            session: $draft,
        );
        $handler->handle($this->message('hello'), $context);

        self::assertIsArray($markup);
        $button = $markup['inline_keyboard'][0][0];
        self::assertSame('expense.add.input.show_card', $button['text']);
        self::assertStringContainsString(':' . $draft->interaction->cardRevision . ':', $button['callback_data']);
    }

    public function testActiveDraftUpdateIsDelegatedToMatchingStep(): void
    {
        $context = $this->createContext();
        $draft = ExpenseDraftSession::createNew($context);
        $draft->interaction->setStep(ExpenseDraftStep::STORE);

        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($draft->draft);
        $repository->expects(self::once())->method('save')->with($draft->draft);

        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::never())->method('sendMessage');

        $update = $this->message('input for the active step');
        $step = $this->createMock(AddExpenseStepInterface::class);
        $step->expects(self::once())->method('supports')->with($draft)->willReturn(true);
        $step->expects(self::once())
            ->method('handle')
            ->with($update, $context, $draft)
            ->willReturn($draft);

        $handler = $this->createHandler($repository, $telegram, $this->createTranslator(), [$step], $draft);
        $handler->handle($update, $context);
    }

    public function testCompletingDraftRefreshesKeyboardWithoutDraftEndedNotification(): void
    {
        $context = $this->createContext();
        $draft = ExpenseDraftSession::createNew($context);
        $draft->interaction->setStep(ExpenseDraftStep::STORE);

        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($draft->draft);
        $repository->expects(self::once())->method('save')->with($draft->draft);

        $translator = $this->createTranslator();
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('sendMessage')
            ->with(111, "\u{2063}", (new MainMenuKeyboard($translator))->build(), 'HTML', true)
            ->willReturn(['result' => ['message_id' => 52]]);
        $telegram->expects(self::never())->method('deleteMessage');

        $update = $this->message('input for the active step');
        $step = $this->createMock(AddExpenseStepInterface::class);
        $step->expects(self::once())->method('supports')->with($draft)->willReturn(true);
        $step->expects(self::once())
            ->method('handle')
            ->with($update, $context, $draft)
            ->willReturnCallback(static function () use ($draft): ExpenseDraftSession {
                $draft->draft->setStatus(ExpenseDraftStatus::SAVED);

                return $draft;
            });

        $handler = $this->createHandler($repository, $telegram, $translator, [$step], $draft);
        $handler->handle($update, $context);
    }

    public function testSavingFromDraftCardRefreshesKeyboardWithoutDraftEndedNotification(): void
    {
        $context = $this->createContext();
        $draft = ExpenseDraftSession::createNew($context);
        $draft->interaction->setStep(ExpenseDraftStep::STORE);
        $draft->interaction->setCardMessage(51);
        $draft->interaction->synchronizeWithDraft($draft->draft->updatedAt);

        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($draft->draft);
        $repository->expects(self::once())->method('save')->with($draft->draft);

        $translator = $this->createTranslator();
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('sendMessage')
            ->with(111, "\u{2063}", (new MainMenuKeyboard($translator))->build(), 'HTML', true)
            ->willReturn(['result' => ['message_id' => 52]]);
        $telegram->expects(self::never())->method('deleteMessage');

        $callbackData = new ExpenseDraftCallbackData();
        $callback = $callbackData->forDraftSession($draft, 'test:save');
        $update = $this->callbackUpdate($callback, 51);
        $step = $this->createMock(AddExpenseStepInterface::class);
        $step->expects(self::once())->method('supports')->with($draft)->willReturn(true);
        $step->expects(self::once())
            ->method('handle')
            ->with($update, $context, $draft)
            ->willReturnCallback(static function () use ($draft): ExpenseDraftSession {
                $draft->draft->setStatus(ExpenseDraftStatus::SAVED);

                return $draft;
            });

        $handler = $this->createHandler($repository, $telegram, $translator, [$step], $draft);
        $handler->handle($update, $context);
    }

    /**
     * @param list<AddExpenseStepInterface> $steps
     */
    private function createHandler(
        ExpenseDraftRepositoryInterface $repository,
        TelegramApiClientInterface $telegram,
        TranslatorInterface $translator,
        array $steps = [],
        ?ExpenseDraftSession $session = null,
        ?ExpenseDraftInteractionStateRepositoryInterface $interactionRepository = null,
        ?ExpenseSaveAttemptRepositoryInterface $saveAttemptRepository = null,
        ?ExpenseHistoryDetailsOpenerInterface $detailsOpener = null,
        ?MessageBusDispatcherInterface $messageBus = null,
    ): AddExpenseFlowHandler {
        if ($interactionRepository === null) {
            $interactionRepository = $this->createMock(ExpenseDraftInteractionStateRepositoryInterface::class);
            $interactionRepository->method('findInteractionState')->willReturn(
                $session === null
                    ? ExpenseDraftInteractionState::createNew(123456, 111, ExpenseDraftStep::STORE)
                    : $session->interaction,
            );
        }
        $messageBus ??= $this->createMock(MessageBusDispatcherInterface::class);
        $callbackData = new ExpenseDraftCallbackData();
        $draftService = new ExpenseDraftService(
            $repository,
            $this->createMock(ExpenseAuthorizationService::class),
            $saveAttemptRepository ?? $this->createMock(ExpenseSaveAttemptRepositoryInterface::class),
        );
        $rateResolution = $this->createMock(ExchangeRateResolutionRequestInterface::class);
        $rateResolution->method('request')->willReturn(
            ExchangeRateResolution::unavailable(new \DateTimeImmutable('2026-01-01', new \DateTimeZone('UTC'))),
        );
        $conversionCalculator = new ExpenseConversionCalculator();
        $conversionReviewAction = new ExpenseConversionReviewAction(
            $rateResolution,
            new ExpenseConversionReviewStateStore($draftService, $interactionRepository),
            $this->createMock(\Psr\Log\LoggerInterface::class),
            new ExpenseConversionLookupKeyGenerator(),
        );
        $screen = new ExpenseDraftScreen(
            new ExpenseCardRenderer($telegram, $translator, new MoneyAmountFormatter()),
            $callbackData,
            $telegram,
            $translator,
            $messageBus,
            new MoneyAmountFormatter(),
            $conversionReviewAction,
            $conversionCalculator,
        );
        $stepRouter = new AddExpenseStepRouter($steps);
        $saveScreen = ExpenseSaveScreenFactory::create($screen, $telegram, $translator);
        $draftCard = new ExpenseDraftCard($screen, $stepRouter, $draftService, $interactionRepository, $saveScreen);
        $mainMenuKeyboard = new MainMenuKeyboard($translator);
        $replyKeyboardUpdater = new ExpenseDraftReplyKeyboardUpdater($telegram, $mainMenuKeyboard, $translator);
        $draftEntry = new ExpenseDraftEntry(
            $draftService,
            $messageBus,
            $interactionRepository,
            $screen,
            $draftCard,
            $saveScreen,
            $replyKeyboardUpdater,
        );

        return new AddExpenseFlowHandler(
            $draftEntry,
            $draftCard,
            $screen,
            $stepRouter,
            $draftService,
            $interactionRepository,
            $mainMenuKeyboard,
            $replyKeyboardUpdater,
            $saveScreen,
            new ExpenseDraftCallbackHandler(
                $draftEntry,
                $draftCard,
                $screen,
                $callbackData,
                $stepRouter,
                $telegram,
                $draftService,
                $interactionRepository,
                $replyKeyboardUpdater,
                new ExpenseDraftCancelAction(
                    $saveScreen,
                    $draftCard,
                    $draftService,
                    $messageBus,
                    $this->createMock(\Psr\Log\LoggerInterface::class),
                ),
                $detailsOpener ?? $this->createMock(ExpenseHistoryDetailsOpenerInterface::class),
            ),
        );
    }

    private function createContext(string $timezone = 'UTC'): TelegramFamilyMemberContext
    {
        $user = new User(123456);
        $family = Family::create(
            'Smiths',
            Timezone::fromString($timezone),
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('PLN'),
        );

        return new TelegramFamilyMemberContext(new TelegramUserContext($user, 'en', 123456, 111), FamilySettingsView::fromFamily($family));
    }

    private function createTranslator(): TranslatorInterface
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $key): string => $key);

        return $translator;
    }

    private function message(string $text): TelegramUpdate
    {
        return TelegramUpdate::fromArray([
            'update_id' => 1,
            'message' => ['message_id' => 10, 'chat' => ['id' => 111], 'text' => $text],
        ]);
    }

    private function callbackUpdate(string $data, int $messageId = 41): TelegramUpdate
    {
        return TelegramUpdate::fromArray([
            'update_id' => 2,
            'callback_query' => [
                'id' => 'callback-id',
                'data' => $data,
                'message' => ['message_id' => $messageId, 'chat' => ['id' => 111]],
            ],
        ]);
    }
}
