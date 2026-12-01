<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow;

use App\Core\Application\Pagination\PaginationPage;
use App\Core\Application\Pagination\StalePaginationCursorException;
use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Core\Infrastructure\Persistence\Redis\UserInteractionState;
use App\Core\Infrastructure\Persistence\Redis\UserInteractionStateRepository;
use App\Expense\Application\Query\ExpenseAllocationView;
use App\Expense\Application\Query\ExpenseHistoryFilters;
use App\Expense\Application\Query\ExpenseHistoryItem;
use App\Expense\Application\Query\GetExpenseHistoryQuery;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryAction;
use App\Presentation\Telegram\Flow\ExpenseHistory\ParseExpenseHistoryCallback;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryFlowHandler;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryInteractionState;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryInteractionStateRepository as HistoryStateRepository;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryScreen;
use App\Presentation\Telegram\Pagination\TelegramPaginationKeyboard;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ExpenseHistoryFlowHandlerTest extends TestCase
{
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
            CallbackActions::EXPENSE_HISTORY_OPEN_PREFIX . $item->expenseId->toRfc4122(),
            $sentKeyboard['inline_keyboard'][0][0]['callback_data'],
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
        $filters = new ExpenseHistoryFilters(storeId: StoreId::generate(), currency: 'USD');
        $page = new PaginationPage([$item], 3, 8, true, true, 'previous-token', 'next-token', null);
        $state = ExpenseHistoryInteractionState::forPage($family->getId(), 111, 501, $page, $filters);

        $restored = ExpenseHistoryInteractionState::fromUserState(
            $state->toUserState(123456),
        );

        self::assertNotNull($restored);
        self::assertTrue($restored->isForCard($family->getId(), 111, 501));
        self::assertTrue($restored->matchesCursor(
            ExpenseHistoryAction::NEXT,
            'next-token',
        ));
        self::assertTrue($restored->containsExpense($item->expenseId));
        self::assertTrue($restored->hasFilters());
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
        $screen->render($context, $emptyPage, new ExpenseHistoryFilters(storeId: StoreId::generate()));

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
        $states = new HistoryStateRepository(new UserInteractionStateRepository($redis));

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

        $screen = $this->createScreen($telegram);
        $handler = new ExpenseHistoryFlowHandler(
            $telegram,
            $messageBus,
            $screen,
            new ParseExpenseHistoryCallback(),
            $states,
            $this->createTranslator(),
        );

        $handler->handle($this->messageUpdate('/history'), $context);
        $handler->handle($this->callbackUpdate(
            'callback-next',
            CallbackActions::EXPENSE_HISTORY_NEXT_PREFIX . 'next-token',
            501,
        ), $context);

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
                $context->activeFamily->getId(),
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
        ), $context);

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
        ), $context);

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
        ), $context);

        $savedState = UserInteractionState::fromArray(
            json_decode((string) $redis->serializedState, true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertSame('add_expense', $savedState->flow);
        self::assertSame('amount', $savedState->step);
        self::assertSame(['draft_id' => 'current-draft'], $savedState->data);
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
            $family ?? $this->createFamily(),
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
                    'expense.history.page' => 'Page %{current}',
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

    private function redisWithState(UserInteractionState $state): ExpenseHistoryTestRedisClient
    {
        $redis = new ExpenseHistoryTestRedisClient();
        $redis->serializedState = json_encode($state->toArray(), JSON_THROW_ON_ERROR);

        return $redis;
    }

    private function createHandler(
        MessageBusDispatcherInterface $messageBus,
        TelegramApiClientInterface $telegram,
        ExpenseHistoryTestRedisClient $redis,
    ): ExpenseHistoryFlowHandler {
        return new ExpenseHistoryFlowHandler(
            $telegram,
            $messageBus,
            $this->createScreen($telegram),
            new ParseExpenseHistoryCallback(),
            new HistoryStateRepository(new UserInteractionStateRepository($redis)),
            $this->createTranslator(),
        );
    }
}

final class ExpenseHistoryTestRedisClient extends Client
{
    public ?string $serializedState = null;

    /**
     * @param array<array-key, mixed> $arguments
     */
    #[\Override]
    public function __call($method, $arguments)
    {
        if ($method === 'get') {
            return $this->serializedState;
        }
        if ($method === 'setex') {
            $this->serializedState = $arguments[2];

            return 'OK';
        }
        if ($method === 'del') {
            $this->serializedState = null;

            return 1;
        }

        throw new \BadMethodCallException('Unexpected Redis command.');
    }
}
