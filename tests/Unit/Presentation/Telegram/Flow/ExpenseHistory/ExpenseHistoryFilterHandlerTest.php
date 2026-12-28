<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseHistory;

use App\Catalog\Application\Query\ListStoresQuery;
use App\Catalog\Application\Query\ListCategoriesQuery;
use App\Catalog\Domain\Entity\Category;
use App\Catalog\Domain\Entity\Store;
use App\Catalog\Domain\ValueObject\StoreName;
use App\Core\Application\Currency;
use App\Core\Application\Pagination\PaginationPage;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Presentation\Telegram\Infrastructure\Persistence\Redis\RedisUserInteractionStateRepository;
use App\Presentation\Telegram\Infrastructure\Persistence\Redis\TelegramInteractionStateRedisKeys;
use App\Presentation\Telegram\Interaction\TelegramChatFenceContext;
use App\Expense\Application\Validation\ExpenseAmountValidator;
use App\Expense\Application\Query\ExpenseHistoryFilters;
use App\Expense\Application\Query\GetExpenseCurrenciesByLastPurchaseQuery;
use App\Expense\Application\Query\GetExpenseHistoryQuery;
use App\Expense\Application\Query\SearchExpensesQuery;
use App\Family\Domain\Entity\Family;
use App\Family\Application\Query\FamilySettingsView;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\ExceptionMapper\CoreExceptionMapper;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryCallback;
use App\Presentation\Telegram\Flow\Expense\AmountParser;
use App\Presentation\Telegram\Flow\Expense\DateParser;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryAction;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryAmountRangeParser;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryDateRangeParser;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryFilterCallbackValidator;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryFilterHandler;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryFilterKeyboard;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryFilterOptionValidator;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryFilterScreen;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryFilterStaleCallbackHandler;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryFilterTextHandler;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryInteractionState;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryInteractionStateRepository;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryPageRenderer;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryScreen;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryView;
use App\Presentation\Telegram\Pagination\TelegramPaginationKeyboard;
use App\Tests\Fixtures\InMemoryTelegramInteractionStateRedisStorage;
use App\Tests\Fixtures\TelegramChatFenceTestContextFactory;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ExpenseHistoryFilterHandlerTest extends TestCase
{
    public function testStoreSelectorTogglesMultipleSelectionsUntilDone(): void
    {
        $context = $this->createContext();
        $store = Store::create($context->activeFamily->familyId, StoreName::fromString('Market'), $context->user->getId());
        $secondStore = Store::create($context->activeFamily->familyId, StoreName::fromString('Corner shop'), $context->user->getId());
        $redis = new ExpenseHistoryFilterTestRedisClient();
        $stateRepository = $this->createStateRepository($redis);
        $stateRepository->save($context->telegramUserId, $this->createState(
            $context,
            ExpenseHistoryView::STORE_SELECTOR,
            new ExpenseHistoryFilters(),
            selectorOptionIds: [$store->getId()->toRfc4122(), $secondStore->getId()->toRfc4122()],
        ));
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::exactly(7))->method('dispatchQuery')
            ->with(self::isInstanceOf(ListStoresQuery::class))
            ->willReturn([$store, $secondStore]);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::exactly(5))->method('answerCallbackQuery')->willReturn(true);
        $telegram->expects(self::exactly(5))->method('editMessageOrReplace')->willReturn(501);
        $handler = $this->createHandler($messageBus, $telegram, $stateRepository);

        $handler->handleCallback(
            $this->callbackUpdate(),
            $context,
            new ExpenseHistoryCallback(ExpenseHistoryAction::SELECT_STORE, value: $store->getId()->toRfc4122()),
            $stateRepository->get($context->telegramUserId),
        );
        $state = $stateRepository->get($context->telegramUserId);
        self::assertNotNull($state);
        self::assertSame(ExpenseHistoryView::STORE_SELECTOR, $state->view);
        self::assertEquals([$store->getId()], $state->editingFilters?->storeIds);

        $handler->handleCallback(
            $this->callbackUpdate(),
            $context,
            new ExpenseHistoryCallback(ExpenseHistoryAction::SELECT_STORE, value: $secondStore->getId()->toRfc4122()),
            $state,
        );
        $state = $stateRepository->get($context->telegramUserId);
        self::assertNotNull($state);
        self::assertEquals([$store->getId(), $secondStore->getId()], $state->editingFilters?->storeIds);

        $handler->handleCallback(
            $this->callbackUpdate(),
            $context,
            new ExpenseHistoryCallback(ExpenseHistoryAction::SELECT_STORE, value: $store->getId()->toRfc4122()),
            $state,
        );
        $state = $stateRepository->get($context->telegramUserId);
        self::assertNotNull($state);
        self::assertEquals([$secondStore->getId()], $state->editingFilters?->storeIds);

        $handler->handleCallback(
            $this->callbackUpdate(),
            $context,
            new ExpenseHistoryCallback(ExpenseHistoryAction::CLEAR_STORE),
            $state,
        );
        $state = $stateRepository->get($context->telegramUserId);
        self::assertNotNull($state);
        self::assertSame(ExpenseHistoryView::STORE_SELECTOR, $state->view);
        self::assertSame([], $state->editingFilters?->storeIds);

        $handler->handleCallback(
            $this->callbackUpdate(),
            $context,
            new ExpenseHistoryCallback(ExpenseHistoryAction::FILTER_BACK),
            $state,
        );
        $doneState = $stateRepository->get($context->telegramUserId);
        self::assertNotNull($doneState);
        self::assertSame(ExpenseHistoryView::FILTERS, $doneState->view);
        self::assertSame([], $doneState->editingFilters?->storeIds);
    }

    public function testCategorySelectorAllowsMultipleSelections(): void
    {
        $context = $this->createContext();
        $category = Category::create($context->activeFamily->familyId, 'Food', $context->user->getId());
        $secondCategory = Category::create($context->activeFamily->familyId, 'Home', $context->user->getId());
        $stateRepository = $this->createStateRepository(new ExpenseHistoryFilterTestRedisClient());
        $stateRepository->save($context->telegramUserId, $this->createState(
            $context,
            ExpenseHistoryView::CATEGORY_SELECTOR,
            new ExpenseHistoryFilters(),
            selectorOptionIds: [$category->getId()->toRfc4122(), $secondCategory->getId()->toRfc4122()],
        ));
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::exactly(4))->method('dispatchQuery')
            ->with(self::isInstanceOf(ListCategoriesQuery::class))
            ->willReturn([$category, $secondCategory]);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::exactly(3))->method('answerCallbackQuery')->willReturn(true);
        $telegram->expects(self::exactly(3))->method('editMessageOrReplace')->willReturn(501);
        $handler = $this->createHandler($messageBus, $telegram, $stateRepository);

        foreach ([$category, $secondCategory] as $selectedCategory) {
            $state = $stateRepository->get($context->telegramUserId);
            $handler->handleCallback(
                $this->callbackUpdate(),
                $context,
                new ExpenseHistoryCallback(ExpenseHistoryAction::SELECT_CATEGORY, value: $selectedCategory->getId()->toRfc4122()),
                $state,
            );
        }

        $state = $stateRepository->get($context->telegramUserId);
        self::assertNotNull($state);
        self::assertSame(ExpenseHistoryView::CATEGORY_SELECTOR, $state->view);
        self::assertEquals([$category->getId(), $secondCategory->getId()], $state->editingFilters?->categoryIds);
        $handler->handleCallback(
            $this->callbackUpdate(),
            $context,
            new ExpenseHistoryCallback(ExpenseHistoryAction::FILTER_BACK),
            $state,
        );

        $doneState = $stateRepository->get($context->telegramUserId);
        self::assertNotNull($doneState);
        self::assertSame(ExpenseHistoryView::FILTERS, $doneState->view);
        self::assertEquals([$category->getId(), $secondCategory->getId()], $doneState->editingFilters?->categoryIds);
    }

    public function testCurrencySelectorUsesOnlyRecentlyUsedCurrenciesInQueryOrder(): void
    {
        $context = $this->createContext();
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())->method('dispatchQuery')->with(self::callback(
            static function (object $query) use ($context): bool {
                self::assertInstanceOf(GetExpenseCurrenciesByLastPurchaseQuery::class, $query);
                self::assertTrue($query->familyId->equals($context->activeFamily->familyId));
                self::assertTrue($query->requestedByUserId->equals($context->user->getId()));
                self::assertSame($context->language, $query->locale);

                return true;
            },
        ))->willReturn([new Currency('EUR', 'Euro'), new Currency('PLN', 'Polish zloty')]);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string => $id,
        );
        $state = $this->createState($context, ExpenseHistoryView::CURRENCY_SELECTOR, new ExpenseHistoryFilters());

        $result = new ExpenseHistoryFilterKeyboard($messageBus, $translator)->build($context, $state);

        self::assertSame(['EUR', 'PLN'], $result->optionIds);
        $buttons = array_merge(...$result->keyboard['inline_keyboard']);
        self::assertSame('EUR — Euro', $buttons[0]['text']);
    }

    public function testApplyCommitsEditingFiltersAndPersistsTheResultsPage(): void
    {
        $context = $this->createContext();
        $store = Store::create($context->activeFamily->familyId, StoreName::fromString('Market'), $context->user->getId());
        $filters = new ExpenseHistoryFilters(storeIds: [$store->getId()]);
        $redis = new ExpenseHistoryFilterTestRedisClient();
        $stateRepository = $this->createStateRepository($redis);
        $stateRepository->save($context->telegramUserId, $this->createState(
            $context,
            ExpenseHistoryView::FILTERS,
            new ExpenseHistoryFilters(),
            $filters,
        ));
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())->method('dispatchQuery')->with(self::callback(
            static function (object $query) use ($context, $store): bool {
                self::assertInstanceOf(SearchExpensesQuery::class, $query);
                self::assertTrue($query->familyId->equals($context->activeFamily->familyId));
                self::assertEquals([$store->getId()], $query->storeIds);

                return true;
            },
        ))->willReturn($this->emptyPage());
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->willReturn(true);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturn(501);
        $handler = $this->createHandler($messageBus, $telegram, $stateRepository);

        $handler->handleCallback(
            $this->callbackUpdate(),
            $context,
            new ExpenseHistoryCallback(ExpenseHistoryAction::APPLY_FILTERS),
            $stateRepository->get($context->telegramUserId),
        );

        $appliedState = $stateRepository->get($context->telegramUserId);
        self::assertNotNull($appliedState);
        self::assertSame(ExpenseHistoryView::PAGE, $appliedState->view);
        self::assertEquals([$store->getId()], $appliedState->filters->storeIds);
    }

    public function testBackRestoresCommittedFiltersInsteadOfDiscardingThem(): void
    {
        $context = $this->createContext();
        $store = Store::create($context->activeFamily->familyId, StoreName::fromString('Committed'), $context->user->getId());
        $filters = new ExpenseHistoryFilters(storeIds: [$store->getId()]);
        $redis = new ExpenseHistoryFilterTestRedisClient();
        $stateRepository = $this->createStateRepository($redis);
        $stateRepository->save($context->telegramUserId, $this->createState(
            $context,
            ExpenseHistoryView::FILTERS,
            $filters,
            new ExpenseHistoryFilters(),
        ));
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())->method('dispatchQuery')->with(self::callback(
            static function (object $query) use ($context, $store): bool {
                self::assertInstanceOf(SearchExpensesQuery::class, $query);
                self::assertTrue($query->familyId->equals($context->activeFamily->familyId));
                self::assertEquals([$store->getId()], $query->storeIds);

                return true;
            },
        ))->willReturn($this->emptyPage());
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->willReturn(true);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturn(501);
        $handler = $this->createHandler($messageBus, $telegram, $stateRepository);

        $handler->handleCallback(
            $this->callbackUpdate(),
            $context,
            new ExpenseHistoryCallback(ExpenseHistoryAction::FILTER_BACK),
            $stateRepository->get($context->telegramUserId),
        );

        $restoredState = $stateRepository->get($context->telegramUserId);
        self::assertNotNull($restoredState);
        self::assertSame(ExpenseHistoryView::PAGE, $restoredState->view);
        self::assertEquals([$store->getId()], $restoredState->filters->storeIds);
    }

    public function testStaleCallbackFromAnotherFamilyReanchorsUnfilteredHistory(): void
    {
        $context = $this->createContext();
        $otherFamily = $this->createFamily();
        $store = Store::create($otherFamily->getId(), StoreName::fromString('Other family'), $context->user->getId());
        $redis = new ExpenseHistoryFilterTestRedisClient();
        $stateRepository = $this->createStateRepository($redis);
        $stateRepository->save($context->telegramUserId, $this->createState(
            $context,
            ExpenseHistoryView::FILTERS,
            new ExpenseHistoryFilters(storeIds: [$store->getId()]),
            new ExpenseHistoryFilters(storeIds: [$store->getId()]),
            family: $otherFamily,
        ));
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())->method('dispatchQuery')->with(self::callback(
            static function (object $query) use ($context): bool {
                self::assertInstanceOf(GetExpenseHistoryQuery::class, $query);
                self::assertTrue($query->familyId->equals($context->activeFamily->familyId));

                return true;
            },
        ))->willReturn($this->emptyPage());
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->with('callback', 'expense.history.stale_action', true)->willReturn(true);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturn(501);
        $handler = $this->createHandler($messageBus, $telegram, $stateRepository);

        $handler->handleCallback(
            $this->callbackUpdate(),
            $context,
            new ExpenseHistoryCallback(ExpenseHistoryAction::APPLY_FILTERS),
            $stateRepository->get($context->telegramUserId),
        );

        $reanchoredState = $stateRepository->get($context->telegramUserId);
        self::assertNotNull($reanchoredState);
        self::assertTrue($reanchoredState->familyId->equals($context->activeFamily->familyId));
        self::assertSame(ExpenseHistoryView::PAGE, $reanchoredState->view);
        self::assertFalse($reanchoredState->filters->isActive());
    }

    public function testStaleCardCallbackDoesNotChangeHistoryState(): void
    {
        $context = $this->createContext();
        $redis = new ExpenseHistoryFilterTestRedisClient();
        $stateRepository = $this->createStateRepository($redis);
        $stateRepository->save($context->telegramUserId, $this->createState(
            $context,
            ExpenseHistoryView::FILTERS,
            new ExpenseHistoryFilters(),
            new ExpenseHistoryFilters(),
        ));
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::never())->method('dispatchQuery');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->with('callback', 'expense.history.stale_action', true)->willReturn(true);
        $telegram->expects(self::never())->method('editMessageOrReplace');
        $handler = $this->createHandler($messageBus, $telegram, $stateRepository);
        $before = $stateRepository->get($context->telegramUserId);
        $serializedBefore = $redis->serializedState;

        $handler->handleCallback(
            $this->callbackUpdate(999),
            $context,
            new ExpenseHistoryCallback(ExpenseHistoryAction::APPLY_FILTERS),
            $before,
        );

        self::assertSame($serializedBefore, $redis->serializedState);
    }

    private function createHandler(
        MessageBusDispatcherInterface $messageBus,
        TelegramApiClientInterface $telegram,
        ExpenseHistoryInteractionStateRepository $stateRepository,
    ): ExpenseHistoryFilterHandler {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string => $id,
        );
        $screen = new ExpenseHistoryScreen($telegram, $translator, new MoneyAmountFormatter(), new TelegramPaginationKeyboard());
        $pageRenderer = new ExpenseHistoryPageRenderer($messageBus, $screen, $stateRepository);
        $filterScreen = new ExpenseHistoryFilterScreen(
            $telegram,
            $translator,
            new MoneyAmountFormatter(),
            new ExpenseHistoryFilterKeyboard($messageBus, $translator),
            $stateRepository,
        );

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
            new ExpenseHistoryFilterStaleCallbackHandler($telegram, $stateRepository, $pageRenderer, $filterScreen, $translator),
            new ExpenseHistoryFilterOptionValidator($messageBus),
            $translator,
        );
    }

    private function createContext(): TelegramFamilyMemberContext
    {
        return new TelegramFamilyMemberContext(
            new TelegramUserContext(new User(123456), 'en', 123456, 111),
            FamilySettingsView::fromFamily($this->createFamily()),
        );
    }

    private function createFamily(): Family
    {
        return Family::create(
            'Smith Family',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('USD'),
            CurrencyCode::fromString('USD'),
        );
    }

    /** @param list<string> $selectorOptionIds */
    private function createState(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryView $view,
        ExpenseHistoryFilters $filters,
        ?ExpenseHistoryFilters $editingFilters = null,
        int $selectorPage = 0,
        array $selectorOptionIds = [],
        ?Family $family = null,
    ): ExpenseHistoryInteractionState {
        $editingFilters ??= $view === ExpenseHistoryView::PAGE ? null : $filters;
        $familyId = $family?->getId() ?? $context->activeFamily->familyId;

        return ExpenseHistoryInteractionState::forPage(
            $familyId,
            $context->chatId,
            501,
            $this->emptyPage(),
            $filters,
        )->transitionTo($view, $editingFilters, $selectorPage, $selectorOptionIds);
    }

    private function createStateRepository(ExpenseHistoryFilterTestRedisClient $redis): ExpenseHistoryInteractionStateRepository
    {
        $keys = new TelegramInteractionStateRedisKeys();
        $context = $redis->fenceContext($keys);

        return new ExpenseHistoryInteractionStateRepository(
            new RedisUserInteractionStateRepository($redis, $keys, $context, 600),
        );
    }

    private function callbackUpdate(int $messageId = 501): TelegramUpdate
    {
        return new TelegramUpdate(
            updateId: 1,
            chatId: 111,
            fromUserId: 123456,
            fromUsername: null,
            fromFirstName: null,
            fromLastName: null,
            languageCode: 'en',
            messageId: null,
            text: null,
            callbackQueryId: 'callback',
            callbackData: null,
            callbackMessageId: $messageId,
        );
    }

    /** @return PaginationPage<never> */
    private function emptyPage(): PaginationPage
    {
        return new PaginationPage([], 1, 8, false, false, null, null, null);
    }
}

final class ExpenseHistoryFilterTestRedisClient extends Client
{
    private InMemoryTelegramInteractionStateRedisStorage $storage;

    private ?TelegramChatFenceContext $fenceContext = null;

    public ?string $serializedState = null;

    public function __construct()
    {
        parent::__construct();
        $this->storage = new InMemoryTelegramInteractionStateRedisStorage();
    }

    /** @param array<array-key, mixed> $arguments */
    #[\Override]
    public function __call($method, $arguments)
    {
        if ($method === 'eval') {
            $result = $this->storage->evaluate($arguments);
            $this->serializedState = $this->storage->valueFor('bot:interaction_state:123456');

            return $result;
        }
        if ($method === 'get') {
            return $this->storage->valueFor((string) $arguments[0]);
        }
        if ($method === 'setex') {
            $this->setRaw((string) $arguments[0], (string) $arguments[2]);

            return 'OK';
        }
        if ($method === 'del') {
            $this->storage->delete((string) $arguments[0]);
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
