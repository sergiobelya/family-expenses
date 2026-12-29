<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow;

use App\Core\Application\Pagination\PaginationPage;
use App\Core\Application\Pagination\StalePaginationCursorException;
use App\Core\Application\CurrencyCatalog;
use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\Infrastructure\Persistence\Redis\RedisUserInteractionStateRepository;
use App\Presentation\Telegram\Infrastructure\Persistence\Redis\TelegramInteractionStateRedisKeys;
use App\Presentation\Telegram\Interaction\TelegramChatFenceContext;
use App\Expense\Application\Query\ExpenseHistoryFilters;
use App\Expense\Application\Result\ExpenseAllocationView;
use App\Expense\Application\Result\ExpenseDetails;
use App\Expense\Application\Result\ExpenseHistoryItem;
use App\Expense\Application\Query\GetExpenseCurrenciesByLastPurchaseQuery;
use App\Expense\Application\Query\GetExpenseDetailsQuery;
use App\Expense\Application\Query\GetExpenseHistoryQuery;
use App\Expense\Application\Query\SearchExpensesQuery;
use App\Expense\Application\Command\DeleteExpenseCommand;
use App\Expense\Application\Command\EditExpenseCommand;
use App\Expense\Application\Validation\ExpenseAllocationCountValidator;
use App\Expense\Application\Validation\ExpenseAmountValidator;
use App\Expense\Domain\Allocation\ExpenseAllocationValidator;
use App\Expense\Domain\Exception\ExpenseNotFoundException;
use App\Expense\Domain\Exception\ExpenseNotAuthorException;
use App\Family\Domain\Entity\Family;
use App\Family\Application\Query\FamilySettingsView;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use App\Presentation\Telegram\Flow\Expense\AmountParser;
use App\Presentation\Telegram\Flow\Expense\DateParser;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryAction;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseDetailsPresenter;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseDetailsScreen;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseDeleteScreen;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseDeleteHandler;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryAmountRangeParser;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryDateRangeParser;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryFilterCallbackValidator;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryFilterHandler;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryFilterKeyboard;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryFilterOptionValidator;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryFilterScreen;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryFilterStaleCallbackHandler;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryFilterTextHandler;
use App\Presentation\Telegram\Flow\ExpenseHistory\ParseExpenseHistoryCallback;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryDetailsHandler;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryFilterHandlerInterface;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryFlowHandler;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryInteractionState;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryInteractionStateRepository as HistoryStateRepository;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryPageRenderer;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryScreen;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryView;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditHandlerInterface;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditAllocation;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditSession;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditView;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditCallbackData;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditHandler;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditScreen;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditSessionValidator;
use App\Tests\Fixtures\InMemoryTelegramInteractionStateRedisStorage;
use App\Tests\Fixtures\TelegramChatFenceTestContextFactory;
use App\Presentation\Telegram\Pagination\TelegramPaginationKeyboard;
use App\Presentation\Telegram\MapExceptionToTranslatableMessage;
use App\Presentation\Telegram\ExceptionMapper\CoreExceptionMapper;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Translation\TranslatorInterface;
use DateTimeImmutable;

final class ExpenseHistoryFlowHandlerTest extends TestCase
{
    public function testSearchRenderingForwardsAllCombinedFilters(): void
    {
        $context = $this->createContext();
        $storeIds = [StoreId::generate(), StoreId::generate()];
        $categoryIds = [CategoryId::generate(), CategoryId::generate()];
        $dateFrom = new DateTimeImmutable('2024-06-05T00:00:00+00:00');
        $dateTo = new DateTimeImmutable('2024-06-07T23:59:59.999999+00:00');
        $filters = new ExpenseHistoryFilters(
            storeIds: $storeIds,
            categoryIds: $categoryIds,
            purchaseDateFrom: $dateFrom,
            purchaseDateTo: $dateTo,
            amountFromMinorUnits: '1025',
            amountToMinorUnits: '5000',
            currency: 'EUR',
        );
        $page = new PaginationPage([], 1, 8, false, false, null, null, null);
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())->method('dispatchQuery')->with(self::callback(
            static function (object $query) use ($context, $storeIds, $categoryIds, $dateFrom, $dateTo): bool {
                self::assertInstanceOf(SearchExpensesQuery::class, $query);
                self::assertTrue($query->familyId->equals($context->activeFamily->familyId));
                self::assertTrue($query->requestedByUserId->equals($context->user->getId()));
                self::assertEquals($storeIds, $query->storeIds);
                self::assertEquals($categoryIds, $query->categoryIds);
                self::assertSame($dateFrom, $query->purchaseDateFrom);
                self::assertSame($dateTo, $query->purchaseDateTo);
                self::assertSame('1025', $query->amountFromMinorUnits);
                self::assertSame('5000', $query->amountToMinorUnits);
                self::assertSame('EUR', $query->currency);

                return true;
            },
        ))->willReturn($page);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('sendMessage')->willReturn(['result' => ['message_id' => 502]]);
        $redis = new ExpenseHistoryTestRedisClient();
        $states = $this->createStateRepository($redis);
        $renderer = new ExpenseHistoryPageRenderer($messageBus, $this->createScreen($telegram), $states);

        $renderer->render($context, null, $filters, null);

        $savedState = $states->get($context->telegramUserId);
        self::assertNotNull($savedState);
        self::assertEquals($storeIds, $savedState->filters->storeIds);
        self::assertEquals($categoryIds, $savedState->filters->categoryIds);
        self::assertSame('EUR', $savedState->filters->currency);
    }

    public function testHistorySlashCommandExitsAwaitedDateInput(): void
    {
        $this->assertHistoryCommandOpensPage('/history');
    }

    public function testLocalizedHistoryCommandExitsAwaitedDateInput(): void
    {
        $this->assertHistoryCommandOpensPage('History');
    }

    public function testEditCallbackStartsExpenseEditHandler(): void
    {
        $context = $this->createContext();
        $item = $this->createItem();
        $page = new PaginationPage([$item], 1, 8, false, false, null, null, null);
        $state = ExpenseHistoryInteractionState::forPage(
            $context->activeFamily->familyId,
            $context->chatId,
            501,
            $page,
            new ExpenseHistoryFilters(),
        );
        $redis = $this->redisWithState($state->toUserState($context->telegramUserId));
        $editHandler = $this->createMock(ExpenseEditHandlerInterface::class);
        $editHandler->method('supportsCallback')->willReturn(false);
        $editHandler->expects(self::once())
            ->method('start')
            ->with(
                self::isInstanceOf(TelegramUpdate::class),
                $context,
                $item->expenseId,
                self::callback(
                    static fn(?ExpenseHistoryInteractionState $restored): bool
                    => $restored !== null && $restored->isForCard($context->activeFamily->familyId, $context->chatId, 501),
                ),
            );
        $handler = $this->createHandler(
            $this->createMock(MessageBusDispatcherInterface::class),
            $this->createMock(TelegramApiClientInterface::class),
            $redis,
            editHandler: $editHandler,
        );
        $update = $this->callbackUpdate('edit-query', CallbackActions::EXPENSE_HISTORY_EDIT_PREFIX . $item->expenseId->toRfc4122(), 501);

        self::assertTrue($handler->supports($update, $context, $state->toUserState($context->telegramUserId)));
        $handler->handle($update, $context, $state->toUserState($context->telegramUserId));
    }

    public function testEditTextInputIsRoutedToEditHandler(): void
    {
        $context = $this->createContext();
        $item = $this->createItem();
        $page = new PaginationPage([$item], 1, 8, false, false, null, null, null);
        $session = new ExpenseEditSession(
            token: 'abcdef123456abcdef123456',
            expenseId: $item->expenseId,
            storeId: $item->storeId,
            storeName: $item->storeName,
            amount: $item->amount,
            currency: $item->currency,
            purchaseDate: $item->purchaseDate,
            allocations: [new ExpenseEditAllocation($item->allocations[0]->categoryId, $item->allocations[0]->categoryName, $item->allocations[0]->amount)],
            view: ExpenseEditView::DATE,
        );
        $state = ExpenseHistoryInteractionState::forPage(
            $context->activeFamily->familyId,
            $context->chatId,
            501,
            $page,
            new ExpenseHistoryFilters(),
        )->withEditSession($session);
        $redis = $this->redisWithState($state->toUserState($context->telegramUserId));
        $editHandler = $this->createMock(ExpenseEditHandlerInterface::class);
        $editHandler->method('supportsCallback')->willReturn(false);
        $editHandler->expects(self::once())->method('handleText')->with(
            self::isInstanceOf(TelegramUpdate::class),
            $context,
            self::callback(
                static fn(?ExpenseHistoryInteractionState $restored): bool
                => $restored?->editSession?->view === ExpenseEditView::DATE,
            ),
        );
        $handler = $this->createHandler(
            $this->createMock(MessageBusDispatcherInterface::class),
            $this->createMock(TelegramApiClientInterface::class),
            $redis,
            editHandler: $editHandler,
        );
        $update = $this->messageUpdate('2026-03-10');
        $userState = $state->toUserState($context->telegramUserId);

        self::assertTrue($handler->supports($update, $context, $userState));
        $handler->handle($update, $context, $userState);
    }

    public function testStartingEditRevalidatesAuthorAndPersistsAnEditSession(): void
    {
        $context = $this->createContext();
        $item = $this->createItem();
        $details = new ExpenseDetails(
            $item->expenseId,
            $item->storeId,
            $item->storeName,
            $item->amount,
            $item->currency,
            new DateTimeImmutable('yesterday', new \DateTimeZone($context->activeFamily->timezone)),
            $context->user->getId(),
            true,
            $item->allocations,
        );
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())->method('dispatchQuery')->with(self::isInstanceOf(GetExpenseDetailsQuery::class))
            ->willReturn($details);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->with('edit-start', null, false)->willReturn(true);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturn(501);
        $redis = new ExpenseHistoryTestRedisClient();
        $handler = $this->createActualEditHandler($messageBus, $telegram, $redis);
        $state = ExpenseHistoryInteractionState::forPage(
            $context->activeFamily->familyId,
            $context->chatId,
            501,
            new PaginationPage([$item], 1, 8, false, false, null, null, null),
            new ExpenseHistoryFilters(),
        );

        $handler->start($this->callbackUpdate('edit-start', 'eh:ed:' . $item->expenseId->toRfc4122(), 501), $context, $item->expenseId, $state);

        $restored = ExpenseHistoryInteractionState::fromUserState($this->stateFromRedis($redis));
        self::assertNotNull($restored);
        self::assertNotNull($restored->editSession);
        self::assertTrue($item->expenseId->equals($restored->editSession->expenseId));
        self::assertSame(ExpenseEditView::EDIT, $restored->editSession->view);
    }

    public function testStartingEditRejectsCallbackWhenCardIsNotOnHistoryPage(): void
    {
        $context = $this->createContext();
        $item = $this->createItem();
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::never())->method('dispatchQuery');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')
            ->with('edit-stale-view', 'expense.history.edit.stale', true)
            ->willReturn(true);
        $handler = $this->createActualEditHandler($messageBus, $telegram, new ExpenseHistoryTestRedisClient());
        $state = ExpenseHistoryInteractionState::forPage(
            $context->activeFamily->familyId,
            $context->chatId,
            501,
            new PaginationPage([$item], 1, 8, false, false, null, null, null),
            new ExpenseHistoryFilters(),
        )->transitionTo(ExpenseHistoryView::FILTERS);

        $handler->start(
            $this->callbackUpdate('edit-stale-view', 'eh:ed:' . $item->expenseId->toRfc4122(), 501),
            $context,
            $item->expenseId,
            $state,
        );
    }

    public function testStartingEditRejectsExpenseOutsideCurrentHistoryPage(): void
    {
        $context = $this->createContext();
        $item = $this->createItem();
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::never())->method('dispatchQuery');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')
            ->with('edit-stale-expense', 'expense.history.edit.stale', true)
            ->willReturn(true);
        $handler = $this->createActualEditHandler($messageBus, $telegram, new ExpenseHistoryTestRedisClient());
        $state = ExpenseHistoryInteractionState::forPage(
            $context->activeFamily->familyId,
            $context->chatId,
            501,
            new PaginationPage([], 1, 8, false, false, null, null, null),
            new ExpenseHistoryFilters(),
        );

        $handler->start(
            $this->callbackUpdate('edit-stale-expense', 'eh:ed:' . $item->expenseId->toRfc4122(), 501),
            $context,
            $item->expenseId,
            $state,
        );
    }

    public function testStartingEditRejectsNonAuthorWithoutRenderingTheEditCard(): void
    {
        $context = $this->createContext();
        $item = $this->createItem();
        $details = new ExpenseDetails(
            $item->expenseId,
            $item->storeId,
            $item->storeName,
            $item->amount,
            $item->currency,
            $item->purchaseDate,
            UserId::generate(),
            false,
            $item->allocations,
        );
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())->method('dispatchQuery')->with(self::isInstanceOf(GetExpenseDetailsQuery::class))
            ->willReturn($details);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->with('edit-not-author', 'expense.not_author', true)->willReturn(true);
        $telegram->expects(self::never())->method('editMessageOrReplace');
        $telegram->expects(self::never())->method('sendMessage');
        $handler = $this->createActualEditHandler($messageBus, $telegram, new ExpenseHistoryTestRedisClient());
        $state = ExpenseHistoryInteractionState::forPage(
            $context->activeFamily->familyId,
            $context->chatId,
            501,
            new PaginationPage([$item], 1, 8, false, false, null, null, null),
            new ExpenseHistoryFilters(),
        );

        $handler->start($this->callbackUpdate('edit-not-author', 'eh:ed:' . $item->expenseId->toRfc4122(), 501), $context, $item->expenseId, $state);
    }

    public function testSavingEditDispatchesValidatedCommandAndReturnsToDetails(): void
    {
        $context = $this->createContext();
        $item = $this->createItem();
        $details = new ExpenseDetails(
            $item->expenseId,
            $item->storeId,
            $item->storeName,
            $item->amount,
            $item->currency,
            new DateTimeImmutable('yesterday', new \DateTimeZone($context->activeFamily->timezone)),
            $context->user->getId(),
            true,
            $item->allocations,
        );
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())->method('dispatchCommand')->with(self::callback(
            static function (object $command) use ($details, $context): bool {
                self::assertInstanceOf(EditExpenseCommand::class, $command);
                self::assertTrue($details->expenseId->equals($command->expenseId));
                self::assertTrue($context->activeFamily->familyId->equals($command->familyId));
                self::assertTrue($context->user->getId()->equals($command->userId));
                self::assertSame($details->amount, $command->amount);
                self::assertSame($details->currency, $command->currency);

                return true;
            },
        ))->willReturn(null);
        $messageBus->expects(self::once())->method('dispatchQuery')->with(self::isInstanceOf(GetExpenseDetailsQuery::class))
            ->willReturn($details);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->with('edit-save', 'expense.history.edit.updated', false)->willReturn(true);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturn(501);
        $redis = new ExpenseHistoryTestRedisClient();
        $handler = $this->createActualEditHandler($messageBus, $telegram, $redis);
        $session = ExpenseEditSession::fromDetails(
            $details,
            CurrencyCode::fromString($context->activeFamily->reportingCurrency),
            $context->activeFamily->defaultExchangeRateProvider,
            Timezone::fromString($context->activeFamily->timezone),
        )->transition(ExpenseEditView::REVIEW);
        $state = ExpenseHistoryInteractionState::forPage(
            $context->activeFamily->familyId,
            $context->chatId,
            501,
            new PaginationPage([$item], 1, 8, false, false, null, null, null),
            new ExpenseHistoryFilters(),
        )->withEditSession($session);
        $callbackData = new ExpenseEditCallbackData();

        $handler->handleCallback(
            $this->callbackUpdate('edit-save', $callbackData->forSession($session, 'save'), 501),
            $context,
            $state,
        );

        $restored = ExpenseHistoryInteractionState::fromUserState($this->stateFromRedis($redis));
        self::assertNotNull($restored);
        self::assertSame(ExpenseHistoryView::PAGE, $restored->view);
        self::assertNull($restored->editSession);
    }

    public function testSaveCallbackCannotSkipTheReviewStep(): void
    {
        $context = $this->createContext();
        $item = $this->createItem();
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::never())->method('dispatchCommand');
        $messageBus->expects(self::never())->method('dispatchQuery');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('answerCallbackQuery')
            ->with('save-before-review', 'expense.history.edit.stale', true)
            ->willReturn(true);
        $handler = $this->createActualEditHandler($messageBus, $telegram, new ExpenseHistoryTestRedisClient());
        $session = new ExpenseEditSession(
            token: 'abcdef123456abcdef123456',
            expenseId: $item->expenseId,
            storeId: $item->storeId,
            storeName: $item->storeName,
            amount: $item->amount,
            currency: $item->currency,
            purchaseDate: $item->purchaseDate,
            allocations: [new ExpenseEditAllocation(
                $item->allocations[0]->categoryId,
                $item->allocations[0]->categoryName,
                $item->allocations[0]->amount,
            )],
            reportingCurrencySnapshot: $context->activeFamily->reportingCurrency,
            providerSnapshot: $context->activeFamily->defaultExchangeRateProvider,
            timezoneSnapshot: Timezone::fromString($context->activeFamily->timezone),
        );
        $state = ExpenseHistoryInteractionState::forPage(
            $context->activeFamily->familyId,
            $context->chatId,
            501,
            new PaginationPage([$item], 1, 8, false, false, null, null, null),
            new ExpenseHistoryFilters(),
        )->withEditSession($session);
        $callbackData = new ExpenseEditCallbackData();

        $handler->handleCallback(
            $this->callbackUpdate('save-before-review', $callbackData->forSession($session, 'save'), 501),
            $context,
            $state,
        );
    }

    public function testAwaitedTextInputUsesProvidedStateWithoutReadingRedis(): void
    {
        $context = $this->createContext();
        $page = new PaginationPage([], 1, 8, false, false, null, null, null);
        $pendingState = ExpenseHistoryInteractionState::forPage(
            $context->activeFamily->familyId,
            $context->chatId,
            501,
            $page,
            new ExpenseHistoryFilters(),
        )->transitionTo(ExpenseHistoryView::DATE_INPUT, new ExpenseHistoryFilters());
        $redis = $this->redisWithState($pendingState->toUserState($context->telegramUserId));
        $filterHandler = $this->createMock(ExpenseHistoryFilterHandlerInterface::class);
        $filterHandler->expects(self::once())->method('handleText')->with(
            self::isInstanceOf(TelegramUpdate::class),
            $context,
            self::callback(static fn(ExpenseHistoryInteractionState $state): bool => $state->view === ExpenseHistoryView::DATE_INPUT),
        );
        $handler = $this->createHandler(
            $this->createMock(MessageBusDispatcherInterface::class),
            $this->createMock(TelegramApiClientInterface::class),
            $redis,
            $filterHandler,
        );
        $update = $this->messageUpdate('2025-01-02');

        $state = $pendingState->toUserState($context->telegramUserId);
        self::assertTrue($handler->supports($update, $context, $state));
        $handler->handle($update, $context, $state);
        self::assertSame(0, $redis->getCalls);
    }

    public function testRendersEscapedHistoryRowsAndSharedCursorNavigation(): void
    {
        $context = $this->createContext();
        $sentText = '';
        $sentKeyboard = [];
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('sendMessage')->willReturnCallback(
            static function (int|string $chatId, string $text, ?array $replyMarkup) use (&$sentText, &$sentKeyboard): array {
                self::assertSame(111, $chatId);
                $sentText = $text;
                $sentKeyboard = $replyMarkup ?? [];

                return ['result' => ['message_id' => 501]];
            },
        );
        $screen = $this->createScreen($telegram);
        $item = $this->createItem('Groceries <Market>', 'Fruit & veg');
        $page = new PaginationPage([$item], 1, 8, false, true, null, 'next-token', null);

        $screen->render($context, $page, new ExpenseHistoryFilters());

        self::assertStringContainsString('Smith &lt;Family&gt;', $sentText);
        self::assertStringContainsString('Groceries &lt;Market&gt;', $sentText);
        self::assertStringContainsString('Fruit &amp; veg', $sentText);
        self::assertSame(
            CallbackActions::EXPENSE_HISTORY_FILTERS,
            $sentKeyboard['inline_keyboard'][0][0]['callback_data'],
        );
        self::assertSame(
            CallbackActions::EXPENSE_HISTORY_OPEN_PREFIX . $item->expenseId->toRfc4122(),
            $sentKeyboard['inline_keyboard'][1][0]['callback_data'],
        );
        self::assertSame(
            CallbackActions::EXPENSE_HISTORY_NEXT_PREFIX . 'next-token',
            $sentKeyboard['inline_keyboard'][2][0]['callback_data'],
        );
    }

    public function testHistoryStateRoundTripsFamilyPageFiltersAndResultIds(): void
    {
        $family = $this->createFamily();
        $item = $this->createItem();
        $storeId = StoreId::generate();
        $filters = new ExpenseHistoryFilters(storeIds: [$storeId], currency: 'USD');
        $page = new PaginationPage([$item], 3, 8, true, true, 'previous-token', 'next-token', null);
        $state = ExpenseHistoryInteractionState::forPage($family->getId(), 111, 501, $page, $filters);

        $restored = ExpenseHistoryInteractionState::fromUserState(
            $state->toUserState(123456),
        );
        $reanchored = $state->withCardMessageId(502);

        self::assertNotNull($restored);
        self::assertTrue($restored->isForCard($family->getId(), 111, 501));
        self::assertTrue($reanchored->isForCard($family->getId(), 111, 502));
        self::assertTrue($state->isForCard($family->getId(), 111, 501));
        self::assertTrue($restored->matchesCursor(
            ExpenseHistoryAction::NEXT,
            'next-token',
        ));
        self::assertTrue($restored->containsExpense($item->expenseId));
        self::assertTrue($restored->hasFilters());
    }

    public function testDetailsReturnRestoresTheSameFilteredHistoryPage(): void
    {
        $context = $this->createContext();
        $item = $this->createItem('Market <One>', 'Food & drinks');
        $storeId = StoreId::generate();
        $filters = new ExpenseHistoryFilters(storeIds: [$storeId], currency: 'USD');
        $page = new PaginationPage([$item], 3, 8, true, true, 'previous-token', 'next-token', null);
        $redis = $this->redisWithState(ExpenseHistoryInteractionState::forPage(
            $context->activeFamily->familyId,
            $context->chatId,
            501,
            $page,
            $filters,
            'current-token',
        )->toUserState($context->telegramUserId));
        $details = new ExpenseDetails(
            $item->expenseId,
            $item->storeId,
            $item->storeName,
            $item->amount,
            $item->currency,
            $item->purchaseDate,
            $context->user->getId(),
            true,
            $item->allocations,
        );
        /** @var list<GetExpenseDetailsQuery|SearchExpensesQuery> $queries */
        $queries = [];
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::exactly(2))->method('dispatchQuery')->willReturnCallback(
            static function (object $query) use (&$queries, $details, $page): ExpenseDetails|PaginationPage {
                $queries[] = $query;
                if ($query instanceof GetExpenseDetailsQuery) {
                    return $details;
                }
                if ($query instanceof SearchExpensesQuery) {
                    return $page;
                }
                throw new \LogicException('Unexpected query dispatched.');
            },
        );
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $answeredCallbacks = [];
        $telegram->expects(self::exactly(2))->method('answerCallbackQuery')->willReturnCallback(
            static function (string $callbackId, ?string $text, bool $showAlert) use (&$answeredCallbacks): bool {
                $answeredCallbacks[] = [$callbackId, $text, $showAlert];

                return true;
            },
        );
        $telegram->expects(self::exactly(2))->method('editMessageOrReplace')->willReturn(501);
        $handler = $this->createHandler($messageBus, $telegram, $redis);

        $handler->handle($this->callbackUpdate(
            'callback-open',
            CallbackActions::EXPENSE_HISTORY_OPEN_PREFIX . $item->expenseId->toRfc4122(),
            501,
        ), $context, $this->stateFromRedis($redis));
        $handler->handle($this->callbackUpdate(
            'callback-back',
            CallbackActions::EXPENSE_HISTORY_BACK,
            501,
        ), $context, $this->stateFromRedis($redis));

        self::assertInstanceOf(GetExpenseDetailsQuery::class, $queries[0]);
        self::assertTrue($queries[0]->familyId->equals($context->activeFamily->familyId));
        self::assertInstanceOf(SearchExpensesQuery::class, $queries[1]);
        self::assertSame('current-token', $queries[1]->cursorToken);
        self::assertEquals([$storeId], $queries[1]->storeIds);
        self::assertSame([
            ['callback-open', null, false],
            ['callback-back', null, false],
        ], $answeredCallbacks);
        $saved = UserInteractionState::fromArray(json_decode((string) $redis->serializedState, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame('current-token', $saved->data['current_cursor']);
        self::assertSame('expense_history', $saved->flow);
    }

    public function testAuthorActionsRevalidateDetailsBeforeShowingTheirPendingAction(): void
    {
        $context = $this->createContext();
        $item = $this->createItem('Market <Shop>');
        $details = new ExpenseDetails(
            $item->expenseId,
            $item->storeId,
            $item->storeName,
            $item->amount,
            $item->currency,
            $item->purchaseDate,
            $context->user->getId(),
            true,
            $item->allocations,
        );
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())->method('dispatchQuery')->willReturnCallback(
            static function (object $query) use ($details, $context): ExpenseDetails {
                self::assertInstanceOf(GetExpenseDetailsQuery::class, $query);
                self::assertTrue($query->expenseId->equals($details->expenseId));
                self::assertTrue($query->familyId->equals($context->activeFamily->familyId));
                self::assertTrue($query->requestedByUserId->equals($context->user->getId()));

                return $details;
            },
        );
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $answers = [];
        $telegram->expects(self::once())->method('answerCallbackQuery')->willReturnCallback(
            static function (string $callbackId, ?string $text, bool $showAlert) use (&$answers): bool {
                $answers[] = [$callbackId, $text, $showAlert];

                return true;
            },
        );
        $confirmationText = '';
        $confirmationKeyboard = [];
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturnCallback(
            static function (
                int|string $chatId,
                int $messageId,
                string $text,
                array $replyMarkup,
                string $replacedCardText,
            ) use (&$confirmationText, &$confirmationKeyboard): int {
                $confirmationText = $text;
                $confirmationKeyboard = $replyMarkup;

                return $messageId;
            },
        );
        $page = new PaginationPage([$item], 1, 8, false, false, null, null, null);
        $state = ExpenseHistoryInteractionState::forPage(
            $context->activeFamily->familyId,
            $context->chatId,
            501,
            $page,
            new ExpenseHistoryFilters(),
        );
        $editHandler = $this->createMock(ExpenseEditHandlerInterface::class);
        $editHandler->method('supportsCallback')->willReturn(false);
        $editHandler->expects(self::once())->method('start')->with(
            self::isInstanceOf(TelegramUpdate::class),
            $context,
            $item->expenseId,
            self::isInstanceOf(ExpenseHistoryInteractionState::class),
        );
        $redis = new ExpenseHistoryTestRedisClient();
        $handler = $this->createHandler(
            $messageBus,
            $telegram,
            $redis,
            editHandler: $editHandler,
        );

        $handler->handle(
            $this->callbackUpdate('callback-edit', CallbackActions::EXPENSE_HISTORY_EDIT_PREFIX . $item->expenseId->toRfc4122(), 501),
            $context,
            $state->toUserState($context->telegramUserId),
        );
        $handler->handle(
            $this->callbackUpdate('callback-delete', CallbackActions::EXPENSE_HISTORY_DELETE_PREFIX . $item->expenseId->toRfc4122(), 501),
            $context,
            $state->toUserState($context->telegramUserId),
        );

        self::assertSame([['callback-delete', null, false]], $answers);
        self::assertStringContainsString('History · Smith &lt;Family&gt;', $confirmationText);
        self::assertStringContainsString('Store: Market &lt;Shop&gt;', $confirmationText);
        self::assertStringContainsString('Purchase date: Mar 10, 2026', $confirmationText);
        self::assertStringContainsString('Original amount: 12.50 USD', $confirmationText);
        self::assertStringContainsString('expense.history.delete.prompt', $confirmationText);
        self::assertSame(
            CallbackActions::EXPENSE_HISTORY_DELETE_CONFIRM,
            $confirmationKeyboard['inline_keyboard'][0][0]['callback_data'],
        );
        self::assertSame(
            CallbackActions::EXPENSE_HISTORY_DELETE_KEEP,
            $confirmationKeyboard['inline_keyboard'][0][1]['callback_data'],
        );
        $savedState = ExpenseHistoryInteractionState::fromUserState($this->stateFromRedis($redis));
        self::assertNotNull($savedState);
        self::assertSame(ExpenseHistoryView::DELETE_CONFIRMATION, $savedState->view);
        self::assertNotNull($savedState->pendingDeleteExpenseId);
        self::assertTrue($item->expenseId->equals($savedState->pendingDeleteExpenseId));
    }

    public function testConfirmDeleteSoftDeletesAndReturnsToFilteredHistoryPage(): void
    {
        $context = $this->createContext();
        $item = $this->createItem();
        $previousItem = $this->createItem('Previous market');
        $filters = new ExpenseHistoryFilters(storeIds: [$item->storeId]);
        $page = new PaginationPage([$item], 3, 8, true, true, 'previous-token', 'next-token', null);
        $state = ExpenseHistoryInteractionState::forPage(
            $context->activeFamily->familyId,
            $context->chatId,
            501,
            $page,
            $filters,
            'current-token',
        )->withDeleteConfirmation($item->expenseId);
        $redis = $this->redisWithState($state->toUserState($context->telegramUserId));
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())->method('dispatchCommand')->willReturnCallback(
            static function (object $command) use ($context, $item): null {
                self::assertInstanceOf(DeleteExpenseCommand::class, $command);
                self::assertTrue($command->expenseId->equals($item->expenseId));
                self::assertTrue($command->familyId->equals($context->activeFamily->familyId));
                self::assertTrue($command->userId->equals($context->user->getId()));

                return null;
            },
        );
        $emptyPage = new PaginationPage([], 3, 8, true, false, 'previous-token', null, null);
        $previousPage = new PaginationPage([$previousItem], 2, 8, true, true, 'older-token', 'next-token', null);
        $queryNumber = 0;
        $messageBus->expects(self::exactly(2))->method('dispatchQuery')->willReturnCallback(
            static function (object $query) use ($context, $filters, $emptyPage, $previousPage, &$queryNumber): PaginationPage {
                ++$queryNumber;
                self::assertInstanceOf(SearchExpensesQuery::class, $query);
                self::assertTrue($query->familyId->equals($context->activeFamily->familyId));
                self::assertEquals($filters->storeIds, $query->storeIds);

                if ($queryNumber === 1) {
                    self::assertSame('current-token', $query->cursorToken);

                    return $emptyPage;
                }

                self::assertSame('previous-token', $query->cursorToken);

                return $previousPage;
            },
        );
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $historyText = '';
        $telegram->expects(self::once())->method('answerCallbackQuery')->with('callback-confirm', null, false)->willReturn(true);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturnCallback(
            static function (
                int|string $chatId,
                int $messageId,
                string $text,
                array $replyMarkup,
                string $replacedCardText,
            ) use (&$historyText): int {
                $historyText = $text;

                return $messageId;
            },
        );
        $handler = $this->createHandler($messageBus, $telegram, $redis);

        $handler->handle(
            $this->callbackUpdate('callback-confirm', CallbackActions::EXPENSE_HISTORY_DELETE_CONFIRM, 501),
            $context,
            $this->stateFromRedis($redis),
        );

        self::assertStringContainsString('Previous market', $historyText);
        self::assertStringContainsString('expense.history.delete.deleted', $historyText);
        self::assertStringNotContainsString('expense.history.empty_filtered', $historyText);
        $savedState = ExpenseHistoryInteractionState::fromUserState($this->stateFromRedis($redis));
        self::assertNotNull($savedState);
        self::assertSame(ExpenseHistoryView::PAGE, $savedState->view);
        self::assertNull($savedState->pendingDeleteExpenseId);
        self::assertSame('previous-token', $savedState->currentCursor);
        self::assertSame(2, $savedState->pageNumber);
        self::assertEquals($filters->storeIds, $savedState->filters->storeIds);
    }

    public function testKeepDeleteReturnsToDetailsAndClearsPendingState(): void
    {
        $context = $this->createContext();
        $item = $this->createItem();
        $filters = new ExpenseHistoryFilters(storeIds: [$item->storeId]);
        $page = new PaginationPage([$item], 2, 8, true, true, 'previous-token', 'next-token', null);
        $state = ExpenseHistoryInteractionState::forPage(
            $context->activeFamily->familyId,
            $context->chatId,
            501,
            $page,
            $filters,
            'current-token',
        )->withDeleteConfirmation($item->expenseId);
        $redis = $this->redisWithState($state->toUserState($context->telegramUserId));
        $details = new ExpenseDetails(
            $item->expenseId,
            $item->storeId,
            $item->storeName,
            $item->amount,
            $item->currency,
            $item->purchaseDate,
            $context->user->getId(),
            true,
            $item->allocations,
        );
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())->method('dispatchQuery')->with(self::callback(
            static function (object $query) use ($item): bool {
                return $query instanceof GetExpenseDetailsQuery
                    && $query->expenseId->equals($item->expenseId);
            },
        ))->willReturn($details);
        $messageBus->expects(self::never())->method('dispatchCommand');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->with('callback-keep', null, false)->willReturn(true);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturn(501);
        $handler = $this->createHandler($messageBus, $telegram, $redis);

        $handler->handle(
            $this->callbackUpdate('callback-keep', CallbackActions::EXPENSE_HISTORY_DELETE_KEEP, 501),
            $context,
            $this->stateFromRedis($redis),
        );

        $savedState = ExpenseHistoryInteractionState::fromUserState($this->stateFromRedis($redis));
        self::assertNotNull($savedState);
        self::assertSame(ExpenseHistoryView::PAGE, $savedState->view);
        self::assertNull($savedState->pendingDeleteExpenseId);
        self::assertSame('current-token', $savedState->currentCursor);
        self::assertEquals($filters->storeIds, $savedState->filters->storeIds);
    }

    public function testStaleDeleteConfirmationDoesNotDispatchCommand(): void
    {
        $context = $this->createContext();
        $item = $this->createItem();
        $page = new PaginationPage([$item], 1, 8, false, false, null, null, null);
        $state = ExpenseHistoryInteractionState::forPage(
            $context->activeFamily->familyId,
            $context->chatId,
            501,
            $page,
            new ExpenseHistoryFilters(),
        );
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::never())->method('dispatchCommand');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')
            ->with('callback-stale', 'expense.history.delete.stale', true)
            ->willReturn(true);
        $handler = $this->createHandler($messageBus, $telegram, new ExpenseHistoryTestRedisClient());

        $handler->handle(
            $this->callbackUpdate('callback-stale', CallbackActions::EXPENSE_HISTORY_DELETE_CONFIRM, 501),
            $context,
            $state->toUserState($context->telegramUserId),
        );
    }

    public function testMembershipLossDuringDeleteRendersAccessNoticeWithoutReadingHistory(): void
    {
        $context = $this->createContext();
        $item = $this->createItem();
        $page = new PaginationPage([$item], 1, 8, false, false, null, null, null);
        $state = ExpenseHistoryInteractionState::forPage(
            $context->activeFamily->familyId,
            $context->chatId,
            501,
            $page,
            new ExpenseHistoryFilters(),
        )->withDeleteConfirmation($item->expenseId);
        $redis = $this->redisWithState($state->toUserState($context->telegramUserId));
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())->method('dispatchCommand')->willThrowException(
            NotFamilyMemberException::forFamily(
                $context->activeFamily->familyId->toRfc4122(),
                $context->user->getId()->toRfc4122(),
            ),
        );
        $messageBus->expects(self::never())->method('dispatchQuery');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $historyText = '';
        $telegram->expects(self::once())->method('answerCallbackQuery')
            ->with('callback-access-lost', 'expense.history.delete.access_lost', true)
            ->willReturn(true);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturnCallback(
            static function (
                int|string $chatId,
                int $messageId,
                string $text,
                array $replyMarkup,
                string $replacedCardText,
            ) use (&$historyText): int {
                $historyText = $text;

                return 502;
            },
        );
        $handler = $this->createHandler($messageBus, $telegram, $redis);

        $handler->handle(
            $this->callbackUpdate('callback-access-lost', CallbackActions::EXPENSE_HISTORY_DELETE_CONFIRM, 501),
            $context,
            $this->stateFromRedis($redis),
        );

        self::assertStringContainsString('expense.history.delete.access_lost', $historyText);
        self::assertStringNotContainsString('expense.history.empty', $historyText);
        $savedState = ExpenseHistoryInteractionState::fromUserState($this->stateFromRedis($redis));
        self::assertNotNull($savedState);
        self::assertSame(ExpenseHistoryView::PAGE, $savedState->view);
        self::assertSame([], $savedState->expenseIds);
        self::assertNull($savedState->pendingDeleteExpenseId);
        self::assertNull($savedState->currentCursor);
    }

    public function testAuthorLossDuringDeleteReturnsToHistoryWithAccessNotice(): void
    {
        $context = $this->createContext();
        $item = $this->createItem();
        $page = new PaginationPage([$item], 2, 8, true, true, 'previous', 'next', null);
        $state = ExpenseHistoryInteractionState::forPage(
            $context->activeFamily->familyId,
            $context->chatId,
            501,
            $page,
            new ExpenseHistoryFilters(),
            'current',
        )->withDeleteConfirmation($item->expenseId);
        $redis = $this->redisWithState($state->toUserState($context->telegramUserId));
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())->method('dispatchCommand')->willThrowException(
            new ExpenseNotAuthorException(
                $item->expenseId->toRfc4122(),
                $context->user->getId()->toRfc4122(),
            ),
        );
        $emptyPage = new PaginationPage([], 1, 8, false, false, null, null, null);
        $messageBus->expects(self::once())->method('dispatchQuery')->willReturn($emptyPage);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $historyText = '';
        $telegram->expects(self::once())->method('answerCallbackQuery')
            ->with('callback-author-lost', 'expense.history.delete.access_lost', true)
            ->willReturn(true);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturnCallback(
            static function (
                int|string $chatId,
                int $messageId,
                string $text,
                array $replyMarkup,
                string $replacedCardText,
            ) use (&$historyText): int {
                $historyText = $text;

                return $messageId;
            },
        );
        $handler = $this->createHandler($messageBus, $telegram, $redis);

        $handler->handle(
            $this->callbackUpdate('callback-author-lost', CallbackActions::EXPENSE_HISTORY_DELETE_CONFIRM, 501),
            $context,
            $this->stateFromRedis($redis),
        );

        self::assertStringContainsString('expense.history.delete.access_lost', $historyText);
        $savedState = ExpenseHistoryInteractionState::fromUserState($this->stateFromRedis($redis));
        self::assertNotNull($savedState);
        self::assertSame(ExpenseHistoryView::PAGE, $savedState->view);
        self::assertNull($savedState->pendingDeleteExpenseId);
    }

    public function testUnavailableExpenseReturnsToHistoryWithNotice(): void
    {
        $context = $this->createContext();
        $item = $this->createItem();
        $filters = new ExpenseHistoryFilters(storeIds: [$item->storeId]);
        $page = new PaginationPage([$item], 2, 8, true, true, 'previous-token', 'next-token', null);
        $redis = $this->redisWithState(ExpenseHistoryInteractionState::forPage(
            $context->activeFamily->familyId,
            $context->chatId,
            501,
            $page,
            $filters,
            'current-token',
        )->toUserState($context->telegramUserId));
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $queries = [];
        $messageBus->expects(self::exactly(2))->method('dispatchQuery')->willReturnCallback(
            static function (object $query) use (&$queries, $item, $page): PaginationPage {
                $queries[] = $query;
                if ($query instanceof GetExpenseDetailsQuery) {
                    throw new ExpenseNotFoundException((string) $item->expenseId);
                }
                self::assertInstanceOf(SearchExpensesQuery::class, $query);
                self::assertEquals([$item->storeId], $query->storeIds);

                return $page;
            },
        );
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->with('callback-open', null, false)->willReturn(true);
        $historyText = '';
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturnCallback(
            static function (
                int|string $chatId,
                int $messageId,
                string $text,
                array $replyMarkup,
                string $replacedCardText,
            ) use (&$historyText): int {
                $historyText = $text;

                return $messageId;
            },
        );
        $handler = $this->createHandler($messageBus, $telegram, $redis);

        $handler->handle($this->callbackUpdate(
            'callback-open',
            CallbackActions::EXPENSE_HISTORY_OPEN_PREFIX . $item->expenseId->toRfc4122(),
            501,
        ), $context, $this->stateFromRedis($redis));

        self::assertStringContainsString('expense.history.unavailable', $historyText);
        self::assertInstanceOf(GetExpenseDetailsQuery::class, $queries[0]);
        self::assertInstanceOf(SearchExpensesQuery::class, $queries[1]);
        self::assertNull($queries[1]->cursorToken);
        self::assertEquals([$item->storeId], $queries[1]->storeIds);
        $saved = UserInteractionState::fromArray(json_decode((string) $redis->serializedState, true, flags: JSON_THROW_ON_ERROR));
        self::assertNull($saved->data['current_cursor']);
        self::assertSame([(string) $item->storeId], $saved->data['filters']['store_ids']);
    }

    public function testNonAuthorCannotUseDeleteAction(): void
    {
        $context = $this->createContext();
        $item = $this->createItem();
        $details = new ExpenseDetails(
            $item->expenseId,
            $item->storeId,
            $item->storeName,
            $item->amount,
            $item->currency,
            $item->purchaseDate,
            UserId::generate(),
            false,
            $item->allocations,
        );
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())->method('dispatchQuery')->willReturn($details);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('answerCallbackQuery')
            ->with('callback-delete', 'expense.not_author', true)
            ->willReturn(true);
        $handler = $this->createHandler($messageBus, $telegram, new ExpenseHistoryTestRedisClient());

        $handler->handle($this->callbackUpdate(
            'callback-delete',
            CallbackActions::EXPENSE_HISTORY_DELETE_PREFIX . $item->expenseId->toRfc4122(),
            501,
        ), $context, null);
    }

    public function testHistoryTableRendersOneButtonPerColumnWithTheSameOpenCallback(): void
    {
        $context = $this->createContext();
        $items = [$this->createItem(), $this->createItem('Second Market')];
        $keyboard = [];
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('sendMessage')->willReturnCallback(
            static function (int|string $chatId, string $text, ?array $replyMarkup) use (&$keyboard): array {
                $keyboard = $replyMarkup ?? [];

                return ['result' => ['message_id' => 501]];
            },
        );

        $this->createScreen($telegram)->render(
            $context,
            new PaginationPage($items, 1, 8, false, false, null, null, null),
            new ExpenseHistoryFilters(),
        );

        $rows = $keyboard['inline_keyboard'];
        self::assertSame(CallbackActions::EXPENSE_HISTORY_FILTERS, $rows[0][0]['callback_data']);
        $amountFormatter = new MoneyAmountFormatter();
        foreach ($items as $index => $item) {
            $row = $rows[$index + 1];
            $expectedDate = (new \IntlDateFormatter(
                $context->language,
                \IntlDateFormatter::MEDIUM,
                \IntlDateFormatter::NONE,
                $context->activeFamily->timezone,
                \IntlDateFormatter::GREGORIAN,
            ))->format($item->purchaseDate);
            self::assertIsArray($row);
            self::assertCount(3, $row);
            self::assertSame($expectedDate, $row[0]['text']);
            self::assertSame($item->storeName, $row[1]['text']);
            self::assertSame(
                $amountFormatter->format($item->amount, $item->currency, $context->language),
                $row[2]['text'],
            );

            $expectedCallback = CallbackActions::EXPENSE_HISTORY_OPEN_PREFIX . $item->expenseId->toRfc4122();
            foreach ($row as $button) {
                self::assertSame($expectedCallback, $button['callback_data']);
            }
        }
    }

    public function testEmptyHistoryAndFilteredEmptyStatesExposeExpectedControls(): void
    {
        $context = $this->createContext();
        $sentTexts = [];
        $sentKeyboards = [];
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::exactly(2))->method('sendMessage')->willReturnCallback(
            static function (int|string $chatId, string $text, ?array $replyMarkup) use (&$sentTexts, &$sentKeyboards): array {
                $sentTexts[] = $text;
                $sentKeyboards[] = $replyMarkup ?? [];

                return ['result' => ['message_id' => 501]];
            },
        );
        $screen = $this->createScreen($telegram);
        $emptyPage = new PaginationPage([], 1, 8, false, false, null, null, null);

        $screen->render($context, $emptyPage, new ExpenseHistoryFilters());
        $screen->render($context, $emptyPage, new ExpenseHistoryFilters(storeIds: [StoreId::generate()]));

        self::assertStringContainsString('expense.history.empty', $sentTexts[0]);
        self::assertStringContainsString('expense.history.empty_filtered', $sentTexts[1]);
        self::assertSame(
            CallbackActions::EXPENSE_HISTORY_CLEAR_FILTERS,
            $sentKeyboards[1]['inline_keyboard'][0][1]['callback_data'],
        );
    }

    public function testNextCallbackEditsTheCurrentCardAndPersistsTheNewPage(): void
    {
        $context = $this->createContext();
        $redis = new ExpenseHistoryTestRedisClient();
        $states = $this->createStateRepository($redis);

        $firstPage = new PaginationPage([$this->createItem()], 1, 8, false, true, null, 'next-token', null);
        $secondPage = new PaginationPage(
            [$this->createItem('Second Market')],
            2,
            8,
            true,
            false,
            'previous-token',
            null,
            null,
        );
        $pages = [$firstPage, $secondPage];
        /** @var list<GetExpenseHistoryQuery> $queries */
        $queries = [];
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::exactly(2))->method('dispatchQuery')->willReturnCallback(
            static function (object $query) use (&$queries, &$pages): PaginationPage {
                if (!$query instanceof GetExpenseHistoryQuery) {
                    throw new \LogicException('The test query must request expense history.');
                }
                $queries[] = $query;
                $page = array_shift($pages);
                if (!$page instanceof PaginationPage) {
                    throw new \LogicException('The test pagination page is missing.');
                }

                return $page;
            },
        );

        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $editedText = '';
        $telegram->expects(self::once())->method('sendMessage')->willReturn(['result' => ['message_id' => 501]]);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturnCallback(
            static function (int|string $chatId, int $messageId, string $text, array $replyMarkup, string $replacedText) use (&$editedText): int {
                $editedText = $text;

                return $messageId;
            },
        );
        $telegram->expects(self::once())->method('answerCallbackQuery')->with('callback-next', null, false);

        $handler = $this->createHandler($messageBus, $telegram, $redis);

        $handler->handle($this->messageUpdate('/history'), $context);
        $handler->handle($this->callbackUpdate(
            'callback-next',
            CallbackActions::EXPENSE_HISTORY_NEXT_PREFIX . 'next-token',
            501,
        ), $context, $this->stateFromRedis($redis));

        self::assertInstanceOf(GetExpenseHistoryQuery::class, $queries[0]);
        self::assertNull($queries[0]->cursorToken);
        self::assertSame('next-token', $queries[1]->cursorToken);
        self::assertStringContainsString('Page 2', $editedText);
        $statePayload = json_decode((string) $redis->serializedState, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(2, $statePayload['data']['page_number']);
        self::assertSame('previous-token', $statePayload['data']['previous_cursor']);
    }

    public function testExpiredCursorRestartsAtTheFirstPageAndAnswersTheCallback(): void
    {
        $context = $this->createContext();
        $item = $this->createItem();
        $originalPage = new PaginationPage([$item], 1, 8, false, true, null, 'next-token', null);
        $redis = $this->redisWithState(
            ExpenseHistoryInteractionState::forPage(
                $context->activeFamily->familyId,
                $context->chatId,
                501,
                $originalPage,
                new ExpenseHistoryFilters(),
            )->toUserState($context->telegramUserId),
        );
        $requests = [];
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::exactly(2))->method('dispatchQuery')->willReturnCallback(
            static function (object $query) use (&$requests, $item): PaginationPage {
                if (!$query instanceof GetExpenseHistoryQuery) {
                    throw new \LogicException('The test query must request expense history.');
                }
                $requests[] = $query;
                if ($query->cursorToken !== null) {
                    throw new StalePaginationCursorException();
                }

                return new PaginationPage([$item], 1, 8, false, false, null, null, null);
            },
        );
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturn(501);
        $telegram->expects(self::once())->method('answerCallbackQuery')->with(
            'callback-expired',
            'expense.history.cursor_expired',
            true,
        );
        $handler = $this->createHandler($messageBus, $telegram, $redis);

        $handler->handle($this->callbackUpdate(
            'callback-expired',
            CallbackActions::EXPENSE_HISTORY_NEXT_PREFIX . 'next-token',
            501,
        ), $context, $this->stateFromRedis($redis));

        self::assertSame('next-token', $requests[0]->cursorToken);
        self::assertNull($requests[1]->cursorToken);
        $statePayload = json_decode((string) $redis->serializedState, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $statePayload['data']['page_number']);
        self::assertNull($statePayload['data']['next_cursor']);
    }

    public function testFamilySwitchReanchorsStaleHistoryCardToTheActiveFamily(): void
    {
        $activeFamily = $this->createFamily('Taylor Family');
        $context = $this->createContext($activeFamily);
        $oldFamily = $this->createFamily();
        $item = $this->createItem();
        $oldPage = new PaginationPage([$item], 1, 8, false, true, null, 'old-token', null);
        $redis = $this->redisWithState(
            ExpenseHistoryInteractionState::forPage(
                $oldFamily->getId(),
                $context->chatId,
                501,
                $oldPage,
                new ExpenseHistoryFilters(),
            )->toUserState($context->telegramUserId),
        );
        $queries = [];
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())->method('dispatchQuery')->willReturnCallback(
            static function (object $query) use (&$queries, $item): PaginationPage {
                if (!$query instanceof GetExpenseHistoryQuery) {
                    throw new \LogicException('The test query must request expense history.');
                }
                $queries[] = $query;

                return new PaginationPage([$item], 1, 8, false, false, null, null, null);
            },
        );
        $editedText = '';
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturnCallback(
            static function (int|string $chatId, int $messageId, string $text, array $replyMarkup, string $replacedText) use (&$editedText): int {
                $editedText = $text;

                return $messageId;
            },
        );
        $telegram->expects(self::once())->method('answerCallbackQuery')->with(
            'callback-old-family',
            'expense.history.stale_action',
            true,
        );
        $handler = $this->createHandler($messageBus, $telegram, $redis);

        $handler->handle($this->callbackUpdate(
            'callback-old-family',
            CallbackActions::EXPENSE_HISTORY_NEXT_PREFIX . 'old-token',
            501,
        ), $context, $this->stateFromRedis($redis));

        self::assertTrue($queries[0]->familyId->equals($activeFamily->getId()));
        self::assertStringContainsString('Taylor Family', $editedText);
        $statePayload = json_decode((string) $redis->serializedState, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($activeFamily->getId()->toRfc4122(), $statePayload['data']['family_id']);
    }

    public function testStaleHistoryCallbackDoesNotReplaceAnotherActiveFlowState(): void
    {
        $context = $this->createContext();
        $activeFlowState = new UserInteractionState(
            $context->telegramUserId,
            'add_expense',
            'amount',
            ['draft_id' => 'current-draft'],
        );
        $redis = $this->redisWithState($activeFlowState);
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::never())->method('dispatchQuery');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::never())->method('editMessageOrReplace');
        $telegram->expects(self::never())->method('sendMessage');
        $telegram->expects(self::once())->method('answerCallbackQuery')->with(
            'callback-old-history',
            'expense.history.stale_action',
            true,
        );
        $handler = $this->createHandler($messageBus, $telegram, $redis);

        $handler->handle($this->callbackUpdate(
            'callback-old-history',
            CallbackActions::EXPENSE_HISTORY_NEXT_PREFIX . 'old-token',
            501,
        ), $context, $this->stateFromRedis($redis));

        $savedState = UserInteractionState::fromArray(
            json_decode((string) $redis->serializedState, true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertSame('add_expense', $savedState->flow);
        self::assertSame('amount', $savedState->step);
        self::assertSame(['draft_id' => 'current-draft'], $savedState->data);
    }

    public function testCompleteHistoryFilterEditAndDeleteJourneyPreservesCardAndState(): void
    {
        $context = $this->createContext();
        $item = $this->createItem();
        $details = new ExpenseDetails(
            $item->expenseId,
            $item->storeId,
            $item->storeName,
            $item->amount,
            $item->currency,
            $item->purchaseDate,
            $context->user->getId(),
            true,
            $item->allocations,
        );
        $historyPage = new PaginationPage([$item], 1, 8, false, false, null, null, null);
        $emptyPage = new PaginationPage([], 1, 8, false, false, null, null, null);
        $deleted = false;
        $queries = [];
        $searchCount = 0;
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::exactly(7))->method('dispatchQuery')->willReturnCallback(
            static function (object $query) use (&$queries, &$searchCount, &$details, $context, $historyPage, $emptyPage): object {
                $queries[] = $query;
                if ($query instanceof GetExpenseHistoryQuery) {
                    self::assertTrue($query->familyId->equals($context->activeFamily->familyId));

                    return $historyPage;
                }
                if ($query instanceof SearchExpensesQuery) {
                    ++$searchCount;
                    self::assertTrue($query->familyId->equals($context->activeFamily->familyId));
                    self::assertSame('2026-03-10', $query->purchaseDateFrom?->format('Y-m-d'));
                    self::assertSame('2026-03-10', $query->purchaseDateTo?->format('Y-m-d'));

                    if ($searchCount === 1) {
                        return $historyPage;
                    }

                    return $emptyPage;
                }
                if ($query instanceof GetExpenseDetailsQuery) {
                    self::assertTrue($query->expenseId->equals($details->expenseId));
                    self::assertTrue($query->familyId->equals($context->activeFamily->familyId));

                    return $details;
                }

                throw new \LogicException('Unexpected query dispatched in the full Expense History journey.');
            },
        );
        $messageBus->expects(self::exactly(2))->method('dispatchCommand')->willReturnCallback(
            static function (object $command) use (&$deleted, &$details, $context): null {
                if ($command instanceof EditExpenseCommand) {
                    self::assertTrue($command->expenseId->equals($details->expenseId));
                    self::assertTrue($command->familyId->equals($context->activeFamily->familyId));
                    self::assertSame('2026-03-11', $command->purchaseDate->format('Y-m-d'));
                    $details = new ExpenseDetails(
                        $details->expenseId,
                        $details->storeId,
                        $details->storeName,
                        $details->amount,
                        $details->currency,
                        $command->purchaseDate,
                        $details->authorUserId,
                        $details->isAuthor,
                        $details->allocations,
                    );

                    return null;
                }
                if ($command instanceof DeleteExpenseCommand) {
                    self::assertTrue($command->expenseId->equals($details->expenseId));
                    self::assertTrue($command->familyId->equals($context->activeFamily->familyId));
                    $deleted = true;

                    return null;
                }

                throw new \LogicException('Unexpected command dispatched in the full Expense History journey.');
            },
        );

        $redis = new ExpenseHistoryTestRedisClient();
        $states = $this->createStateRepository($redis);
        $translator = $this->createTranslator();
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $editedCards = [];
        $telegram->expects(self::once())->method('sendMessage')->willReturn(['result' => ['message_id' => 501]]);
        $telegram->expects(self::exactly(10))->method('answerCallbackQuery')->willReturn(true);
        $telegram->method('editMessageOrReplace')->willReturnCallback(
            static function (
                int|string $chatId,
                int $messageId,
                string $text,
                array $replyMarkup,
                string $replacedCardText,
            ) use (&$editedCards): int {
                $editedCards[] = ['message_id' => $messageId, 'text' => $text, 'keyboard' => $replyMarkup];

                return $messageId;
            },
        );

        $pageRenderer = new ExpenseHistoryPageRenderer($messageBus, $this->createScreen($telegram), $states);
        $detailsScreen = new ExpenseDetailsScreen($telegram, $translator, new MoneyAmountFormatter());
        $detailsPresenter = new ExpenseDetailsPresenter($messageBus, $detailsScreen);
        $filterScreen = new ExpenseHistoryFilterScreen(
            $telegram,
            $translator,
            new MoneyAmountFormatter(),
            new ExpenseHistoryFilterKeyboard($messageBus, $translator),
            $states,
        );
        $filterHandler = $this->createActualFilterHandler(
            messageBus: $messageBus,
            telegram: $telegram,
            pageRenderer: $pageRenderer,
            filterScreen: $filterScreen,
            states: $states,
            translator: $translator,
        );
        $handler = new ExpenseHistoryFlowHandler(
            $telegram,
            $pageRenderer,
            new ParseExpenseHistoryCallback(),
            new ExpenseHistoryDetailsHandler($telegram, $detailsPresenter, $pageRenderer, $states),
            $this->createActualEditHandler($messageBus, $telegram, $redis),
            new ExpenseDeleteHandler(
                $telegram,
                $messageBus,
                $detailsPresenter,
                new ExpenseDeleteScreen($telegram, $translator, new MoneyAmountFormatter()),
                $pageRenderer,
                $states,
                $translator,
            ),
            $filterHandler,
            $translator,
        );

        $handler->handle($this->messageUpdate('/history'), $context);
        $this->dispatchHistoryCallback($handler, $context, $redis, 'filters', CallbackActions::EXPENSE_HISTORY_FILTERS);
        self::assertSame(ExpenseHistoryView::FILTERS, ExpenseHistoryInteractionState::fromUserState($this->stateFromRedis($redis))?->view);
        $this->dispatchHistoryCallback($handler, $context, $redis, 'date', CallbackActions::EXPENSE_HISTORY_FILTER_DATE);
        self::assertTrue($handler->supports(
            $this->messageUpdate('2026-03-10'),
            $context,
            $this->stateFromRedis($redis),
        ));
        $handler->handle($this->messageUpdate('2026-03-10'), $context, $this->stateFromRedis($redis));
        $this->dispatchHistoryCallback($handler, $context, $redis, 'apply', CallbackActions::EXPENSE_HISTORY_APPLY_FILTERS);
        $filteredState = ExpenseHistoryInteractionState::fromUserState($this->stateFromRedis($redis));
        self::assertNotNull($filteredState);
        self::assertSame(ExpenseHistoryView::PAGE, $filteredState->view);
        self::assertTrue($filteredState->filters->isActive());

        $this->dispatchHistoryCallback(
            $handler,
            $context,
            $redis,
            'open',
            CallbackActions::EXPENSE_HISTORY_OPEN_PREFIX . $item->expenseId->toRfc4122(),
        );
        $detailsCard = $editedCards[array_key_last($editedCards) ?? 0] ?? null;
        self::assertNotNull($detailsCard);
        $authorDetailsKeyboard = $detailsCard['keyboard']['inline_keyboard'];
        self::assertSame(CallbackActions::EXPENSE_HISTORY_EDIT_PREFIX . $item->expenseId->toRfc4122(), $authorDetailsKeyboard[0][0]['callback_data']);
        self::assertSame(CallbackActions::EXPENSE_HISTORY_DELETE_PREFIX . $item->expenseId->toRfc4122(), $authorDetailsKeyboard[0][1]['callback_data']);

        $this->dispatchHistoryCallback(
            $handler,
            $context,
            $redis,
            'edit',
            CallbackActions::EXPENSE_HISTORY_EDIT_PREFIX . $item->expenseId->toRfc4122(),
        );
        $editSession = ExpenseHistoryInteractionState::fromUserState($this->stateFromRedis($redis))?->editSession;
        self::assertNotNull($editSession);
        $editCallbackData = new ExpenseEditCallbackData();
        $this->dispatchHistoryCallback(
            $handler,
            $context,
            $redis,
            'edit-date',
            $editCallbackData->forSession($editSession, 'date'),
        );
        $handler->handle($this->messageUpdate('2026-03-11'), $context, $this->stateFromRedis($redis));
        $editSession = ExpenseHistoryInteractionState::fromUserState($this->stateFromRedis($redis))?->editSession;
        self::assertNotNull($editSession);
        $this->dispatchHistoryCallback(
            $handler,
            $context,
            $redis,
            'review',
            $editCallbackData->forSession($editSession, 'review'),
        );
        $editSession = ExpenseHistoryInteractionState::fromUserState($this->stateFromRedis($redis))?->editSession;
        self::assertNotNull($editSession);
        self::assertSame(ExpenseEditView::REVIEW, $editSession->view);
        $this->dispatchHistoryCallback(
            $handler,
            $context,
            $redis,
            'save',
            $editCallbackData->forSession($editSession, 'save'),
        );
        self::assertNull(ExpenseHistoryInteractionState::fromUserState($this->stateFromRedis($redis))?->editSession);

        $this->dispatchHistoryCallback(
            $handler,
            $context,
            $redis,
            'delete',
            CallbackActions::EXPENSE_HISTORY_DELETE_PREFIX . $item->expenseId->toRfc4122(),
        );
        self::assertSame(
            ExpenseHistoryView::DELETE_CONFIRMATION,
            ExpenseHistoryInteractionState::fromUserState($this->stateFromRedis($redis))?->view,
        );
        $this->dispatchHistoryCallback($handler, $context, $redis, 'confirm-delete', CallbackActions::EXPENSE_HISTORY_DELETE_CONFIRM);

        $finalState = ExpenseHistoryInteractionState::fromUserState($this->stateFromRedis($redis));
        self::assertTrue($deleted);
        self::assertNotNull($finalState);
        self::assertSame(ExpenseHistoryView::PAGE, $finalState->view);
        self::assertTrue($finalState->filters->isActive());
        self::assertSame([], $finalState->expenseIds);
        self::assertNull($finalState->pendingDeleteExpenseId);
        self::assertCount(7, $queries);
        self::assertCount(12, $editedCards);
        self::assertSame([501], array_values(array_unique(array_column($editedCards, 'message_id'))));
        $finalCard = array_pop($editedCards);
        self::assertNotNull($finalCard);
        self::assertStringContainsString('expense.history.delete.deleted', $finalCard['text']);
    }

    public function testExpenseDetailsHideEditAndDeleteControlsFromNonAuthor(): void
    {
        $context = $this->createContext();
        $item = $this->createItem();
        $details = new ExpenseDetails(
            $item->expenseId,
            $item->storeId,
            $item->storeName,
            $item->amount,
            $item->currency,
            $item->purchaseDate,
            UserId::generate(),
            false,
            $item->allocations,
        );
        $keyboard = [];
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturnCallback(
            static function (
                int|string $chatId,
                int $messageId,
                string $text,
                array $replyMarkup,
                string $replacedCardText,
            ) use (&$keyboard): int {
                $keyboard = $replyMarkup['inline_keyboard'];

                return $messageId;
            },
        );

        (new ExpenseDetailsScreen($telegram, $this->createTranslator(), new MoneyAmountFormatter()))
            ->render($context, $details, 501);

        self::assertSame(1, count($keyboard));
        self::assertCount(1, $keyboard[0]);
        self::assertSame(
            CallbackActions::EXPENSE_HISTORY_BACK,
            $keyboard[0][0]['callback_data'],
        );
    }

    public function testEditIsAvailableFromExpenseDetailsOpenedAfterSaving(): void
    {
        $context = $this->createContext();
        $item = $this->createItem();
        $details = new ExpenseDetails(
            $item->expenseId,
            $item->storeId,
            $item->storeName,
            $item->amount,
            $item->currency,
            $item->purchaseDate,
            $context->user->getId(),
            true,
            $item->allocations,
        );
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())->method('dispatchQuery')->with(self::callback(
            static function (object $query) use ($context, $item): bool {
                self::assertInstanceOf(GetExpenseDetailsQuery::class, $query);
                self::assertTrue($query->expenseId->equals($item->expenseId));
                self::assertTrue($query->familyId->equals($context->activeFamily->familyId));

                return true;
            },
        ))->willReturn($details);
        $redis = new ExpenseHistoryTestRedisClient();
        $states = $this->createStateRepository($redis);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturn(502);
        $detailsPresenter = new ExpenseDetailsPresenter(
            $messageBus,
            new ExpenseDetailsScreen($telegram, $this->createTranslator(), new MoneyAmountFormatter()),
        );
        $pageRenderer = new ExpenseHistoryPageRenderer($messageBus, $this->createScreen($telegram), $states);

        (new ExpenseHistoryDetailsHandler($telegram, $detailsPresenter, $pageRenderer, $states))
            ->openSavedExpense($context, $item->expenseId, 501);

        $userState = $this->stateFromRedis($redis);
        $historyState = ExpenseHistoryInteractionState::fromUserState($userState);
        self::assertNotNull($historyState);
        self::assertSame(502, $historyState->cardMessageId);
        $editHandler = $this->createMock(ExpenseEditHandlerInterface::class);
        $editHandler->method('supportsCallback')->willReturn(false);
        $editHandler->expects(self::once())->method('start')->with(
            self::isInstanceOf(TelegramUpdate::class),
            $context,
            $item->expenseId,
            self::callback(
                static fn(?ExpenseHistoryInteractionState $state): bool => $state !== null
                    && $state->isForCard($context->activeFamily->familyId, $context->chatId, 502),
            ),
        );

        $this->createHandler($messageBus, $telegram, $redis, editHandler: $editHandler)->handle(
            $this->callbackUpdate(
                'edit-saved-expense',
                CallbackActions::EXPENSE_HISTORY_EDIT_PREFIX . $item->expenseId->toRfc4122(),
                502,
            ),
            $context,
            $userState,
        );
    }

    public function testEditAllocationWithNoAmountShowsZeroOnClickableButton(): void
    {
        $context = $this->createContext();
        $item = $this->createItem();
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::never())->method('dispatchQuery');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')
            ->with('open-allocations', null, false)
            ->willReturn(true);
        $keyboard = [];
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturnCallback(
            static function (
                int|string $chatId,
                int $messageId,
                string $text,
                array $replyMarkup,
                string $replacedCardText,
            ) use (&$keyboard): int {
                $keyboard = $replyMarkup;

                return $messageId;
            },
        );
        $session = new ExpenseEditSession(
            token: 'abcdef123456abcdef123456',
            expenseId: $item->expenseId,
            storeId: $item->storeId,
            storeName: $item->storeName,
            amount: $item->amount,
            currency: $item->currency,
            purchaseDate: $item->purchaseDate,
            allocations: [new ExpenseEditAllocation(null, null, null)],
        );
        $state = ExpenseHistoryInteractionState::forSavedExpenseCard(
            $context->activeFamily->familyId,
            $context->chatId,
            501,
            ExpenseHistoryPageRenderer::PAGE_SIZE,
            $item->expenseId,
        )->withEditSession($session);
        $callbackData = new ExpenseEditCallbackData();
        $handler = $this->createActualEditHandler($messageBus, $telegram, new ExpenseHistoryTestRedisClient());

        $handler->handleCallback(
            $this->callbackUpdate('open-allocations', $callbackData->forSession($session, 'allocations'), 501),
            $context,
            $state,
        );

        $amountButton = $keyboard['inline_keyboard'][1][0];
        self::assertSame('0.00 USD', $amountButton['text']);
        self::assertSame(
            $callbackData->forSession($session->transition(ExpenseEditView::CATEGORIES), 'aa:0'),
            $amountButton['callback_data'],
        );
    }

    public function testEditSaveLogsUnexpectedCommandFailure(): void
    {
        $context = $this->createContext();
        $item = $this->createItem();
        $exception = new \RuntimeException('Persistence failed.');
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())
            ->method('dispatchCommand')
            ->with(self::isInstanceOf(EditExpenseCommand::class))
            ->willThrowException($exception);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'Failed to save edited expense.',
            self::callback(static function (array $contextData) use ($context, $exception, $item): bool {
                self::assertSame((string) $item->expenseId, $contextData['expenseId']);
                self::assertSame((string) $context->activeFamily->familyId, $contextData['familyId']);
                self::assertSame((string) $context->user->getId(), $contextData['userId']);
                self::assertSame($exception, $contextData['exception']);

                return true;
            }),
        );
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->with(
            'save-failed',
            'expense.history.edit.save_failed',
            true,
        );
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturn(502);
        $redis = new ExpenseHistoryTestRedisClient();
        $session = new ExpenseEditSession(
            token: 'abcdef123456abcdef123456',
            expenseId: $item->expenseId,
            storeId: $item->storeId,
            storeName: $item->storeName,
            amount: $item->amount,
            currency: $item->currency,
            purchaseDate: $item->purchaseDate,
            allocations: [
                new ExpenseEditAllocation(
                    $item->allocations[0]->categoryId,
                    $item->allocations[0]->categoryName,
                    $item->allocations[0]->amount,
                ),
            ],
            view: ExpenseEditView::REVIEW,
            reportingCurrencySnapshot: $context->activeFamily->reportingCurrency,
            providerSnapshot: $context->activeFamily->defaultExchangeRateProvider,
            timezoneSnapshot: Timezone::fromString($context->activeFamily->timezone),
        );
        $state = ExpenseHistoryInteractionState::forSavedExpenseCard(
            $context->activeFamily->familyId,
            $context->chatId,
            501,
            ExpenseHistoryPageRenderer::PAGE_SIZE,
            $item->expenseId,
        )->withEditSession($session);
        $handler = $this->createActualEditHandler($messageBus, $telegram, $redis, $logger);

        $handler->handleCallback(
            $this->callbackUpdate('save-failed', (new ExpenseEditCallbackData())->forSession($session, 'save'), 501),
            $context,
            $state,
        );
    }

    private function createScreen(TelegramApiClientInterface $telegram): ExpenseHistoryScreen
    {
        return new ExpenseHistoryScreen(
            $telegram,
            $this->createTranslator(),
            new MoneyAmountFormatter(),
            new TelegramPaginationKeyboard(),
        );
    }

    private function createContext(?Family $family = null): TelegramFamilyMemberContext
    {
        return new TelegramFamilyMemberContext(
            new TelegramUserContext(new User(123456), 'en', 123456, 111),
            FamilySettingsView::fromFamily($family ?? $this->createFamily()),
        );
    }

    private function createFamily(string $name = 'Smith <Family>'): Family
    {
        return Family::create(
            $name,
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('USD'),
            CurrencyCode::fromString('USD'),
        );
    }

    /**
     * @return ExpenseHistoryItem
     */
    private function createItem(string $storeName = 'Market', string $categoryName = 'Food'): ExpenseHistoryItem
    {
        return new ExpenseHistoryItem(
            ExpenseId::generate(),
            StoreId::generate(),
            $storeName,
            '12.50',
            'USD',
            new \DateTimeImmutable('2026-03-10T12:00:00+00:00'),
            [new ExpenseAllocationView(CategoryId::generate(), $categoryName, '12.50')],
        );
    }

    private function createTranslator(): TranslatorInterface
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static function (string $id, array $parameters = []): string {
                $message = match ($id) {
                    'expense.history.header' => '🧾 <b>History · %{family_name}</b>',
                    'expense.history.details.store' => '🏪 Store: %{store_name}',
                    'expense.history.details.date' => '📅 Purchase date: %{date}',
                    'expense.history.details.original_amount' => '💰 Original amount: %{amount}',
                    'expense.history.page' => 'Page %{current}',
                    'main_menu.history' => 'History',
                    default => $id,
                };

                return strtr($message, $parameters);
            },
        );

        return $translator;
    }

    private function messageUpdate(string $text): TelegramUpdate
    {
        return new TelegramUpdate(
            updateId: 1,
            chatId: 111,
            fromUserId: 123456,
            fromUsername: null,
            fromFirstName: null,
            fromLastName: null,
            languageCode: 'en',
            messageId: 1,
            text: $text,
            callbackQueryId: null,
            callbackData: null,
            callbackMessageId: null,
        );
    }

    private function callbackUpdate(string $queryId, string $data, int $messageId): TelegramUpdate
    {
        return new TelegramUpdate(
            updateId: 2,
            chatId: 111,
            fromUserId: 123456,
            fromUsername: null,
            fromFirstName: null,
            fromLastName: null,
            languageCode: 'en',
            messageId: null,
            text: null,
            callbackQueryId: $queryId,
            callbackData: $data,
            callbackMessageId: $messageId,
        );
    }

    public function testCurrencySearchBackReturnsToTheListItWasOpenedFrom(): void
    {
        foreach ([
            [ExpenseEditView::CURRENCY, 'ur'],
            [ExpenseEditView::CURRENCY_ALL, 'ua'],
        ] as [$sourceView, $expectedBackAction]) {
            $context = $this->createContext();
            $expenseId = ExpenseId::generate();
            $session = new ExpenseEditSession(
                str_repeat('a', 24),
                $expenseId,
                StoreId::generate(),
                'Market',
                '10.00',
                'EUR',
                new DateTimeImmutable('2026-03-01'),
                [],
                $sourceView,
            );
            $state = ExpenseHistoryInteractionState::forSavedExpenseCard(
                $context->activeFamily->familyId,
                $context->chatId,
                501,
                8,
                $expenseId,
            )->withEditSession($session);
            $redis = new ExpenseHistoryTestRedisClient();
            $recentCurrencies = (new CurrencyCatalog())->forCodes([
                CurrencyCode::fromString('EUR'),
                CurrencyCode::fromString('PLN'),
            ], 'en');
            $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
            $messageBus->method('dispatchQuery')->willReturn($recentCurrencies);
            $markups = [];
            $telegram = $this->createMock(TelegramApiClientInterface::class);
            $telegram->expects(self::exactly(2))->method('answerCallbackQuery')->willReturn(true);
            $telegram->expects(self::exactly(3))->method('editMessageOrReplace')->willReturnCallback(
                static function (int|string $chatId, int $messageId, string $text, ?array $markup = null) use (&$markups): int {
                    $markups[] = $markup;

                    return $messageId;
                },
            );
            $handler = $this->createActualEditHandler($messageBus, $telegram, $redis);
            $callbackData = new ExpenseEditCallbackData();

            $handler->handleCallback(
                $this->callbackUpdate('search', $callbackData->forSession($session, 'us'), 501),
                $context,
                $state,
            );
            $searchState = ExpenseHistoryInteractionState::fromUserState($this->stateFromRedis($redis));
            self::assertNotNull($searchState);
            $handler->handleText($this->messageUpdate('GBP'), $context, $searchState);

            $searchMarkup = $markups[1];
            self::assertIsArray($searchMarkup);
            $backCallback = null;
            foreach ($searchMarkup['inline_keyboard'] as $row) {
                foreach ($row as $button) {
                    if ($button['text'] === 'expense.history.edit.back') {
                        $backCallback = $button['callback_data'];
                    }
                }
            }
            self::assertIsString($backCallback);
            $parsedBackCallback = $callbackData->parse($backCallback);
            self::assertNotNull($parsedBackCallback);
            self::assertSame($expectedBackAction, $parsedBackCallback['action']);

            $searchState = ExpenseHistoryInteractionState::fromUserState($this->stateFromRedis($redis));
            self::assertNotNull($searchState);
            $handler->handleCallback(
                $this->callbackUpdate('back', $backCallback, 501),
                $context,
                $searchState,
            );

            $restoredState = ExpenseHistoryInteractionState::fromUserState($this->stateFromRedis($redis));
            self::assertSame($sourceView, $restoredState?->editSession?->view);
        }
    }

    public function testEditCurrencySelectorTogglesBetweenOtherAndRecentlyUsedCurrencies(): void
    {
        $context = $this->createContext();
        $expenseId = ExpenseId::generate();
        $session = new ExpenseEditSession(
            str_repeat('a', 24),
            $expenseId,
            StoreId::generate(),
            'Market',
            '10.00',
            'CAD',
            new DateTimeImmutable('2026-03-01'),
            [],
            ExpenseEditView::CURRENCY,
        );
        $state = ExpenseHistoryInteractionState::forSavedExpenseCard(
            $context->activeFamily->familyId,
            $context->chatId,
            501,
            8,
            $expenseId,
        )->withEditSession($session);
        $redis = new ExpenseHistoryTestRedisClient();
        $recentCurrencies = (new CurrencyCatalog())->forCodes([
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('CAD'),
            CurrencyCode::fromString('USD'),
        ], 'en');
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())
            ->method('dispatchQuery')
            ->with(self::callback(
                static fn(object $query): bool => $query instanceof GetExpenseCurrenciesByLastPurchaseQuery,
            ))
            ->willReturn($recentCurrencies);
        $markups = [];
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::exactly(2))->method('answerCallbackQuery')->willReturn(true);
        $telegram->expects(self::exactly(2))->method('editMessageOrReplace')->willReturnCallback(
            static function (int|string $chatId, int $messageId, string $text, ?array $markup = null) use (&$markups): int {
                $markups[] = $markup;

                return $messageId;
            },
        );
        $handler = $this->createActualEditHandler($messageBus, $telegram, $redis);
        $callbackData = new ExpenseEditCallbackData();

        $handler->handleCallback(
            $this->callbackUpdate('all', $callbackData->forSession($session, 'ua'), 501),
            $context,
            $state,
        );
        $allState = ExpenseHistoryInteractionState::fromUserState($this->stateFromRedis($redis));
        $allSession = $allState?->editSession;
        self::assertNotNull($allState);
        self::assertNotNull($allSession);
        $handler->handleCallback(
            $this->callbackUpdate('recent', $callbackData->forSession($allSession, 'ur'), 501),
            $context,
            $allState,
        );

        $recentState = ExpenseHistoryInteractionState::fromUserState($this->stateFromRedis($redis));
        self::assertSame(ExpenseEditView::CURRENCY, $recentState?->editSession?->view);
        $allCodes = array_map(
            static fn($currency): string => $currency->code,
            array_slice((new CurrencyCatalog())->all('en'), 0, 8),
        );
        self::assertCount(2, $markups);
        self::assertIsArray($markups[0]);
        self::assertIsArray($markups[1]);
        self::assertSame($allCodes, $this->currencyCodesFromKeyboard($markups[0], $allCodes));
        self::assertContains('expense.history.edit.other_currencies', $this->keyboardButtonTexts($markups[1]));
        self::assertSame(
            ['EUR', 'PLN', 'CAD', 'USD', 'UAH'],
            $this->currencyCodesFromKeyboard($markups[1], ['CAD', 'EUR', 'PLN', 'USD', 'UAH']),
        );
    }

    private function redisWithState(UserInteractionState $state): ExpenseHistoryTestRedisClient
    {
        $redis = new ExpenseHistoryTestRedisClient();
        $redis->setRaw(
            'bot:interaction_state:' . $state->telegramUserId,
            json_encode($state->toArray(), JSON_THROW_ON_ERROR),
        );

        return $redis;
    }

    private function createStateRepository(ExpenseHistoryTestRedisClient $redis): HistoryStateRepository
    {
        $keys = new TelegramInteractionStateRedisKeys();
        $context = $redis->fenceContext($keys);

        return new HistoryStateRepository(new RedisUserInteractionStateRepository($redis, $keys, $context, 600));
    }

    private function stateFromRedis(ExpenseHistoryTestRedisClient $redis): ?UserInteractionState
    {
        if ($redis->serializedState === null) {
            return null;
        }

        return UserInteractionState::fromArray(
            json_decode($redis->serializedState, true, flags: JSON_THROW_ON_ERROR),
        );
    }

    /** @param list<string> $expectedCodes
     *  @param array<string, mixed> $markup
     *  @return list<string>
     */
    private function currencyCodesFromKeyboard(array $markup, array $expectedCodes): array
    {
        return array_values(array_filter(
            array_map(
                static fn(string $text): string => explode(' — ', $text, 2)[0],
                $this->keyboardButtonTexts($markup),
            ),
            static fn(string $code): bool => in_array($code, $expectedCodes, true),
        ));
    }

    /** @param array<string, mixed> $markup
     *  @return list<string>
     */
    private function keyboardButtonTexts(array $markup): array
    {
        $texts = [];
        foreach ($markup['inline_keyboard'] ?? [] as $row) {
            foreach ($row as $button) {
                if (isset($button['text']) && is_string($button['text'])) {
                    $texts[] = $button['text'];
                }
            }
        }

        return $texts;
    }

    private function dispatchHistoryCallback(
        ExpenseHistoryFlowHandler $handler,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryTestRedisClient $redis,
        string $queryId,
        string $callbackData,
    ): void {
        $handler->handle(
            $this->callbackUpdate($queryId, $callbackData, 501),
            $context,
            $this->stateFromRedis($redis),
        );
    }

    private function createHandler(
        MessageBusDispatcherInterface $messageBus,
        TelegramApiClientInterface $telegram,
        ExpenseHistoryTestRedisClient $redis,
        ?ExpenseHistoryFilterHandlerInterface $filterHandler = null,
        ?ExpenseEditHandlerInterface $editHandler = null,
    ): ExpenseHistoryFlowHandler {
        $states = $this->createStateRepository($redis);
        $translator = $this->createTranslator();
        $detailsScreen = new ExpenseDetailsScreen($telegram, $translator, new MoneyAmountFormatter());
        $pageRenderer = new ExpenseHistoryPageRenderer($messageBus, $this->createScreen($telegram), $states);
        $detailsPresenter = new ExpenseDetailsPresenter($messageBus, $detailsScreen);
        $detailsHandler = new ExpenseHistoryDetailsHandler(
            $telegram,
            $detailsPresenter,
            $pageRenderer,
            $states,
        );
        $deleteHandler = new ExpenseDeleteHandler(
            $telegram,
            $messageBus,
            $detailsPresenter,
            new ExpenseDeleteScreen($telegram, $translator, new MoneyAmountFormatter()),
            $pageRenderer,
            $states,
            $translator,
        );
        if ($editHandler === null) {
            $editHandler = $this->createMock(ExpenseEditHandlerInterface::class);
            $editHandler->method('supportsCallback')->willReturn(false);
        }
        if ($filterHandler === null) {
            $filterHandler = $this->createMock(ExpenseHistoryFilterHandlerInterface::class);
            $filterHandler->method('supports')->willReturn(false);
        }

        return new ExpenseHistoryFlowHandler(
            $telegram,
            $pageRenderer,
            new ParseExpenseHistoryCallback(),
            $detailsHandler,
            $editHandler,
            $deleteHandler,
            $filterHandler,
            $translator,
        );
    }

    private function createActualEditHandler(
        MessageBusDispatcherInterface $messageBus,
        TelegramApiClientInterface $telegram,
        ExpenseHistoryTestRedisClient $redis,
        ?LoggerInterface $logger = null,
    ): ExpenseEditHandler {
        $states = $this->createStateRepository($redis);
        $translator = $this->createTranslator();
        $detailsScreen = new ExpenseDetailsScreen($telegram, $translator, new MoneyAmountFormatter());
        $pageRenderer = new ExpenseHistoryPageRenderer($messageBus, $this->createScreen($telegram), $states);
        $amountValidator = new ExpenseAmountValidator();
        $allocationCountValidator = new ExpenseAllocationCountValidator();
        $sessionValidator = new ExpenseEditSessionValidator(
            $amountValidator,
            $allocationCountValidator,
            new ExpenseAllocationValidator(),
        );
        $callbackData = new ExpenseEditCallbackData();
        $selectorScreen = new \App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditSelectorScreen(
            $messageBus,
            new CurrencyCatalog(),
            $callbackData,
            $sessionValidator,
            new MoneyAmountFormatter(),
            $translator,
        );
        $rateResolution = $this->createMock(\App\Currency\Application\RateResolution\ExchangeRateResolutionRequestInterface::class);
        $rateResolution->method('request')->willReturnCallback(
            static fn(\App\Currency\Application\RateResolution\ExchangeRateLookupRequest $request): \App\Currency\Application\RateResolution\ExchangeRateResolution
                => \App\Currency\Application\RateResolution\ExchangeRateResolution::unavailable($request->requestedRateDate),
        );
        $conversionAction = new \App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditConversionAction(
            $rateResolution,
            new NullLogger(),
            new \App\Expense\Application\Conversion\ExpenseConversionLookupKeyGenerator(),
        );
        $conversionPresentation = new \App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditConversionPresentation(
            $callbackData,
            new \App\Expense\Application\Conversion\ExpenseConversionCalculator(),
            new MoneyAmountFormatter(),
            $translator,
        );
        $detailsPresenter = new ExpenseDetailsPresenter($messageBus, $detailsScreen);
        $editScreen = new ExpenseEditScreen(
            $telegram,
            $selectorScreen,
            $translator,
            new MoneyAmountFormatter(),
            $callbackData,
            $sessionValidator,
            $conversionPresentation,
        );
        $sessionPresenter = new \App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditSessionPresenter(
            $editScreen,
            $detailsPresenter,
            $pageRenderer,
            $states,
        );
        $conversionCallbackHandler = new \App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditConversionCallbackHandler(
            $telegram,
            $sessionPresenter,
            $conversionAction,
            $translator,
        );
        $exceptionMapper = new MapExceptionToTranslatableMessage([]);
        $saveHandler = new \App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditSaveHandler(
            $telegram,
            $messageBus,
            $sessionPresenter,
            $sessionValidator,
            new DateParser(),
            $exceptionMapper,
            $logger ?? new NullLogger(),
            $translator,
        );
        $callbackHandler = new \App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditCallbackHandler(
            $telegram,
            $messageBus,
            $sessionPresenter,
            $sessionValidator,
            $saveHandler,
            $callbackData,
            $conversionAction,
            $conversionCallbackHandler,
            $translator,
        );
        $textHandler = new \App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditTextHandler(
            $sessionPresenter,
            $sessionValidator,
            new AmountParser($amountValidator),
            new DateParser(),
            $exceptionMapper,
            $translator,
            new \App\Presentation\Telegram\Flow\Expense\ManualExpenseRateParser(),
            $conversionAction,
        );

        return new ExpenseEditHandler(
            $telegram,
            $detailsPresenter,
            $sessionPresenter,
            $callbackHandler,
            $textHandler,
            $callbackData,
            $translator,
        );
    }

    private function createActualFilterHandler(
        MessageBusDispatcherInterface $messageBus,
        TelegramApiClientInterface $telegram,
        ExpenseHistoryPageRenderer $pageRenderer,
        ExpenseHistoryFilterScreen $filterScreen,
        HistoryStateRepository $states,
        TranslatorInterface $translator,
    ): ExpenseHistoryFilterHandler {
        return new ExpenseHistoryFilterHandler(
            $telegram,
            $pageRenderer,
            $filterScreen,
            new ExpenseHistoryFilterTextHandler(
                $filterScreen,
                new ExpenseHistoryDateRangeParser(new DateParser()),
                new ExpenseHistoryAmountRangeParser(new AmountParser(new ExpenseAmountValidator())),
                new CoreExceptionMapper(),
                $translator,
            ),
            new ExpenseHistoryFilterCallbackValidator(),
            new ExpenseHistoryFilterStaleCallbackHandler(
                $telegram,
                $states,
                $pageRenderer,
                $filterScreen,
                $translator,
            ),
            new ExpenseHistoryFilterOptionValidator($messageBus),
            $translator,
        );
    }

    private function assertHistoryCommandOpensPage(string $command): void
    {
        $context = $this->createContext();
        $page = new PaginationPage([], 1, 8, false, false, null, null, null);
        $pendingState = ExpenseHistoryInteractionState::forPage(
            $context->activeFamily->familyId,
            $context->chatId,
            501,
            $page,
            new ExpenseHistoryFilters(),
        )->transitionTo(ExpenseHistoryView::DATE_INPUT, new ExpenseHistoryFilters());
        $redis = $this->redisWithState($pendingState->toUserState($context->telegramUserId));
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())->method('dispatchQuery')->with(self::isInstanceOf(GetExpenseHistoryQuery::class))
            ->willReturn($page);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('sendMessage')->willReturn(['result' => ['message_id' => 502]]);
        $filterHandler = $this->createMock(ExpenseHistoryFilterHandlerInterface::class);
        $filterHandler->expects(self::never())->method('handleText');
        $handler = $this->createHandler($messageBus, $telegram, $redis, $filterHandler);
        $update = $this->messageUpdate($command);

        $state = $pendingState->toUserState($context->telegramUserId);
        self::assertTrue($handler->supports($update, $context, $state));
        $handler->handle($update, $context, $state);
        self::assertSame(0, $redis->getCalls);

        $restored = ExpenseHistoryInteractionState::fromUserState(UserInteractionState::fromArray(
            json_decode((string) $redis->serializedState, true, flags: JSON_THROW_ON_ERROR),
        ));
        self::assertNotNull($restored);
        self::assertSame(ExpenseHistoryView::PAGE, $restored->view);
        self::assertFalse($restored->filters->isActive());
    }
}

final class ExpenseHistoryTestRedisClient extends Client
{
    private InMemoryTelegramInteractionStateRedisStorage $storage;

    private ?TelegramChatFenceContext $fenceContext = null;

    public ?string $serializedState = null;
    public int $getCalls = 0;

    public function __construct()
    {
        parent::__construct();
        $this->storage = new InMemoryTelegramInteractionStateRedisStorage();
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    #[\Override]
    public function __call($method, $arguments)
    {
        if ($method === 'eval') {
            $script = (string) ($arguments[0] ?? '');
            if (str_contains($script, 'telegram_interaction_state_read')) {
                ++$this->getCalls;
            }
            $result = $this->storage->evaluate($arguments);
            $this->serializedState = $this->storage->valueFor('bot:interaction_state:123456');

            return $result;
        }
        if ($method === 'get') {
            ++$this->getCalls;

            return $this->storage->valueFor((string) $arguments[0]);
        }
        if ($method === 'setex') {
            $this->setRaw((string) $arguments[0], (string) $arguments[2]);

            return 'OK';
        }
        if ($method === 'del') {
            $key = (string) $arguments[0];
            $this->storage->delete($key);
            $this->serializedState = $this->storage->valueFor('bot:interaction_state:123456');

            return 1;
        }

        throw new \BadMethodCallException('Unexpected Redis command.');
    }

    public function setRaw(string $key, string $value): void
    {
        $this->storage->setRaw($key, $value);
        $this->serializedState = $this->storage->valueFor('bot:interaction_state:123456');
    }

    public function fenceContext(TelegramInteractionStateRedisKeys $keys): TelegramChatFenceContext
    {
        $this->fenceContext ??= TelegramChatFenceTestContextFactory::activate($this, 123456, 111, $keys);

        return $this->fenceContext;
    }
}
