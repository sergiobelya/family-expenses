<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow;

use App\Catalog\Application\CatalogAccess;
use App\Catalog\Application\FamilyCatalogLockInterface;
use App\Catalog\Application\Query\CatalogSearchInterface;
use App\Catalog\Domain\Repository\CatalogRepositoryInterface;
use App\Catalog\Domain\Entity\Category;
use App\Catalog\Domain\Entity\Store;
use App\Catalog\Domain\ValueObject\StoreName;
use App\Core\Domain\ValueObject\{
    CurrencyCode,
    Timezone,
    UserId
};
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Core\Infrastructure\Persistence\Redis\UserInteractionState;
use App\Core\Infrastructure\Persistence\Redis\UserInteractionStateRepository;
use App\Expense\Application\ExpenseAuthorizationService;
use App\Expense\Application\ExpenseDraftService;
use App\Expense\Application\Draft\ExpenseDraftRepositoryInterface;
use App\Expense\Domain\Repository\ExpenseSaveAttemptRepositoryInterface;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\Catalog\CatalogEntryScreen;
use App\Presentation\Telegram\Flow\Catalog\CatalogFlowUtils;
use App\Presentation\Telegram\Flow\Catalog\StoreAliasScreen;
use App\Presentation\Telegram\Flow\Catalog\StoreDefaultCategoryScreen;
use App\Presentation\Telegram\Flow\Catalog\StoreEntryScreen;
use App\Presentation\Telegram\Flow\CatalogFlowHandler;
use App\Presentation\Telegram\Flow\MainMenuFlowHandler;
use App\Presentation\Telegram\Keyboard\InlineOptionSelector;
use App\Presentation\Telegram\Keyboard\MainMenuKeyboard;
use App\Presentation\Telegram\MapExceptionToTranslatableMessage;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class CatalogFlowHandlerTest extends TestCase
{
    private function createHandler(
        CatalogRepositoryInterface $repository,
        FamilyMemberRepositoryInterface $members,
        UserInteractionStateRepository $states,
        TelegramApiClientInterface $telegram,
        TranslatorInterface $translator,
        ?CatalogEntryScreen $storeScreen = null,
    ): CatalogFlowHandler {
        $lock = $this->createMock(FamilyCatalogLockInterface::class);
        $access = new CatalogAccess($members, $lock);
        $exceptionMapper = new MapExceptionToTranslatableMessage([]);
        $commandBus = $this->createMock(MessageBusDispatcherInterface::class);
        $optionSelector = new InlineOptionSelector();
        $search = $this->createMock(CatalogSearchInterface::class);
        $search->method('stores')->willReturn([]);
        $search->method('categories')->willReturn([]);

        $utils = new CatalogFlowUtils($telegram, $states, $commandBus, $translator);
        $storeScreen ??= $this->createMock(CatalogEntryScreen::class);
        $categoryScreen = $this->createMock(CatalogEntryScreen::class);
        $realStoreScreen = new StoreEntryScreen($utils, $repository, $search, $exceptionMapper);
        $aliasScreen = new StoreAliasScreen($utils, $realStoreScreen, $repository, $exceptionMapper);
        $defaultCategoryScreen = new StoreDefaultCategoryScreen($utils, $realStoreScreen, $repository, $optionSelector);

        return new CatalogFlowHandler(
            $utils,
            $storeScreen,
            $categoryScreen,
            $aliasScreen,
            $defaultCategoryScreen,
            $access,
            $states,
            $telegram,
        );
    }

    public function testAliasConflictEditWithMissingStateDoesNotReferenceUndefinedStoreId(): void
    {
        $family = Family::create(
            'Smiths',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('USD'),
            CurrencyCode::fromString('USD'),
        );
        $user = new User(123456);
        $repository = $this->createMock(CatalogRepositoryInterface::class);
        $members = $this->createMock(FamilyMemberRepositoryInterface::class);
        $members->expects(self::once())
            ->method('isMember')
            ->with($family->getId(), $user->getId())
            ->willReturn(true);
        $states = $this->createMock(UserInteractionStateRepository::class);
        $states->expects(self::never())->method('get');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->with('callback-id');
        $telegram->expects(self::never())->method('sendMessage');
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $key): string => $key);
        $handler = $this->createHandler($repository, $members, $states, $telegram, $translator);
        $context = new TelegramFamilyMemberContext(new TelegramUserContext($user, 'en', 123456, 111), $family);
        $update = TelegramUpdate::fromArray([
            'update_id' => 4,
            'callback_query' => [
                'id' => 'callback-id',
                'from' => ['id' => 123456],
                'message' => ['message_id' => 9, 'chat' => ['id' => 111]],
                'data' => 'catalog:alias:conflict:edit',
            ],
        ]);

        self::assertTrue($handler->supports($update, $context));
        $handler->handle($update, $context, null);
    }

    public function testSimilarNameConfirmationProcessesWarningStateAsExplicitConfirmation(): void
    {
        $this->assertWarningConfirmationHandled('warning', true);
    }

    public function testStaleSimilarNameConfirmationDoesNotProcessCurrentState(): void
    {
        $this->assertWarningConfirmationHandled('store_name', false);
    }

    public function testSimilarNameConfirmationFromOldWarningCardDoesNotProcessCurrentWarning(): void
    {
        $this->assertWarningConfirmationHandled('warning', false, 10);
    }

    private function assertWarningConfirmationHandled(string $step, bool $shouldProcess, int $stateMessageId = 9): void
    {
        $family = Family::create(
            'Smiths',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('USD'),
            CurrencyCode::fromString('USD'),
        );
        $user = new User(123456);
        $context = new TelegramFamilyMemberContext(new TelegramUserContext($user, 'en', 123456, 111), $family);
        $state = new UserInteractionState(123456, CatalogFlowUtils::FLOW_NAME, $step, [
            'type' => 'store',
            'operation' => 'create',
            'value' => 'Apteka Galla',
            'message_id' => $stateMessageId,
        ]);
        $repository = $this->createMock(CatalogRepositoryInterface::class);
        $members = $this->createMock(FamilyMemberRepositoryInterface::class);
        $members->expects(self::once())->method('isMember')->with($family->getId(), $user->getId())->willReturn(true);
        $states = $this->createMock(UserInteractionStateRepository::class);
        $states->expects(self::never())->method('get');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->with('callback-id');
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $key): string => $key);
        $storeScreen = $this->createMock(CatalogEntryScreen::class);
        if ($shouldProcess) {
            $storeScreen->expects(self::once())->method('processNameInput')->with(
                $context,
                $state->data,
                'Apteka Galla',
                true,
            );
        } else {
            $storeScreen->expects(self::never())->method('processNameInput');
        }
        $handler = $this->createHandler($repository, $members, $states, $telegram, $translator, $storeScreen);
        $update = TelegramUpdate::fromArray([
            'update_id' => 5,
            'callback_query' => [
                'id' => 'callback-id',
                'from' => ['id' => 123456],
                'message' => ['message_id' => 9, 'chat' => ['id' => 111]],
                'data' => CallbackActions::CATALOG_WARNING_CONFIRM,
            ],
        ]);

        $handler->handle($update, $context, $state);
    }

    public function testDefaultCategoryPickerUsesSearchableInlineSelector(): void
    {
        $family = Family::create(
            'Smiths',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('USD'),
            CurrencyCode::fromString('USD'),
        );
        $user = new User(123456);
        $userId = UserId::generate();
        $store = Store::create($family->getId(), StoreName::fromString('Market'), $userId);
        $category = Category::create($family->getId(), 'Groceries', $userId);
        $repository = $this->createMock(CatalogRepositoryInterface::class);
        $repository->expects(self::once())
            ->method('findStore')
            ->with($family->getId(), $store->getId())
            ->willReturn($store);
        $repository->expects(self::once())
            ->method('findCategories')
            ->with($family->getId())
            ->willReturn([$category]);
        $members = $this->createMock(FamilyMemberRepositoryInterface::class);
        $members->expects(self::once())
            ->method('isMember')
            ->with($family->getId(), $user->getId())
            ->willReturn(true);
        $states = $this->createMock(UserInteractionStateRepository::class);
        $states->method('get')->willReturn(null);
        $states->expects(self::once())->method('set');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->with('callback-id');
        $markup = null;
        $telegram->expects(self::once())
            ->method('sendMessage')
            ->willReturnCallback(static function (int $chatId, string $text, array $keyboard) use (&$markup): array {
                $markup = $keyboard;

                return ['ok' => true, 'result' => ['message_id' => 10]];
            });
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $key): string => $key);
        $handler = $this->createHandler($repository, $members, $states, $telegram, $translator);
        $context = new TelegramFamilyMemberContext(new TelegramUserContext($user, 'en', 123456, 111), $family);
        $update = TelegramUpdate::fromArray([
            'update_id' => 3,
            'callback_query' => [
                'id' => 'callback-id',
                'from' => ['id' => 123456],
                'message' => ['message_id' => 9, 'chat' => ['id' => 111]],
                'data' => 'catalog:def-cat:open:' . $store->getId(),
            ],
        ]);

        self::assertTrue($handler->supports($update, $context));
        $handler->handle($update, $context);

        self::assertIsArray($markup);
        $callbackData = array_column(
            array_merge(...($markup['inline_keyboard'] ?? [])),
            'callback_data',
        );
        self::assertContains('catalog:def-cat:search', $callbackData);
        self::assertContains('catalog:def-cat:set:none', $callbackData);
        self::assertContains('catalog:def-cat:set:' . $category->getId(), $callbackData);
    }

    public function testDefaultCategoryPickerPaginationPreservesStoreIdAndSearchQuery(): void
    {
        $family = Family::create(
            'Smiths',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('USD'),
            CurrencyCode::fromString('USD'),
        );
        $user = new User(123456);
        $context = new TelegramFamilyMemberContext(new TelegramUserContext($user, 'en', 123456, 111), $family);
        $userId = UserId::generate();
        $store = Store::create($family->getId(), StoreName::fromString('Market'), $userId);
        $storeUuid = $store->getId()->toUuid();
        $state = new UserInteractionState(123456, CatalogFlowUtils::FLOW_NAME, 'default_category', [
            'store_id' => (string) $storeUuid,
            'query' => 'groceries',
        ]);
        $categories = array_map(
            static fn(int $index): Category => Category::create($family->getId(), 'Groceries ' . $index, $userId),
            range(1, 24),
        );
        $repository = $this->createMock(CatalogRepositoryInterface::class);
        $repository->expects(self::once())
            ->method('findStore')
            ->with($family->getId(), $store->getId())
            ->willReturn($store);
        $repository->expects(self::once())
            ->method('findCategories')
            ->with($family->getId())
            ->willReturn($categories);
        $members = $this->createMock(FamilyMemberRepositoryInterface::class);
        $members->expects(self::once())
            ->method('isMember')
            ->with($family->getId(), $user->getId())
            ->willReturn(true);
        $states = $this->createMock(UserInteractionStateRepository::class);
        $states->method('get')->willReturn(null);
        $states->expects(self::once())
            ->method('set')
            ->with(self::callback(static function (UserInteractionState $savedState) use ($storeUuid): bool {
                self::assertSame((string) $storeUuid, $savedState->data['store_id']);
                self::assertSame('groceries', $savedState->data['query']);
                self::assertSame(2, $savedState->data['page']);

                return true;
            }));
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->with('callback-id');
        $telegram->expects(self::once())
            ->method('sendMessage')
            ->willReturn(['ok' => true, 'result' => ['message_id' => 10]]);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $key): string => $key);
        $handler = $this->createHandler($repository, $members, $states, $telegram, $translator);
        $update = TelegramUpdate::fromArray([
            'update_id' => 6,
            'callback_query' => [
                'id' => 'callback-id',
                'from' => ['id' => 123456],
                'message' => ['message_id' => 9, 'chat' => ['id' => 111]],
                'data' => 'catalog:def-cat:page:2',
            ],
        ]);

        $handler->handle($update, $context, $state);
    }

    public function testStoreMenuOpensFamilyScopedStoreList(): void
    {
        $family = Family::create(
            'Smiths',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('USD'),
            CurrencyCode::fromString('USD'),
        );
        $user = new User(123456);
        $repository = $this->createMock(CatalogRepositoryInterface::class);

        $members = $this->createMock(FamilyMemberRepositoryInterface::class);
        $members->expects(self::once())->method('isMember')->with(
            $family->getId(),
            $user->getId(),
        )->willReturn(true);
        $stateRepository = $this->createMock(UserInteractionStateRepository::class);
        $stateRepository->method('get')->willReturn(null);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $key): string => $key);

        $lock = $this->createMock(FamilyCatalogLockInterface::class);
        $access = new CatalogAccess($members, $lock);
        $exceptionMapper = new MapExceptionToTranslatableMessage([]);
        $commandBus = $this->createMock(MessageBusDispatcherInterface::class);
        $optionSelector = new InlineOptionSelector();
        $search = $this->createMock(CatalogSearchInterface::class);
        $search->method('stores')->willReturn([]);
        $search->method('categories')->willReturn([]);

        $utils = new CatalogFlowUtils($telegram, $stateRepository, $commandBus, $translator);
        $storeScreen = $this->createMock(CatalogEntryScreen::class);
        $storeScreen->expects(self::once())->method('renderList')->with($this->isInstanceOf(TelegramFamilyMemberContext::class), 0);
        $categoryScreen = $this->createMock(CatalogEntryScreen::class);
        $realStoreScreen = new StoreEntryScreen($utils, $repository, $search, $exceptionMapper);
        $aliasScreen = new StoreAliasScreen($utils, $realStoreScreen, $repository, $exceptionMapper);
        $defaultCategoryScreen = new StoreDefaultCategoryScreen($utils, $realStoreScreen, $repository, $optionSelector);

        $handler = new CatalogFlowHandler(
            $utils,
            $storeScreen,
            $categoryScreen,
            $aliasScreen,
            $defaultCategoryScreen,
            $access,
            $stateRepository,
            $telegram,
        );
        $context = new TelegramFamilyMemberContext(new TelegramUserContext($user, 'en', 123456, 111), $family);
        $update = TelegramUpdate::fromArray([
            'update_id' => 1,
            'message' => ['message_id' => 9, 'chat' => ['id' => 111], 'text' => 'main_menu.stores'],
        ]);

        self::assertTrue($handler->supports($update, $context));
        $handler->handle($update, $context);
    }

    public function testMenuButtonIsNotClaimedByMainMenuPlaceholder(): void
    {
        $family = Family::create(
            'Smiths',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('USD'),
            CurrencyCode::fromString('USD'),
        );
        $user = new User(123456);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $key): string => $key);
        $members = $this->createMock(FamilyMemberRepositoryInterface::class);
        $handler = new MainMenuFlowHandler(
            $this->createMock(TelegramApiClientInterface::class),
            new MainMenuKeyboard($translator),
            $members,
            $translator,
            new ExpenseDraftService(
                $this->createMock(ExpenseDraftRepositoryInterface::class),
                $this->createMock(ExpenseAuthorizationService::class),
                $this->createMock(ExpenseSaveAttemptRepositoryInterface::class),
            ),
        );
        $context = new TelegramFamilyMemberContext(new TelegramUserContext($user, 'en', 123456, 111), $family);
        $update = TelegramUpdate::fromArray([
            'update_id' => 2,
            'message' => ['message_id' => 10, 'chat' => ['id' => 111], 'text' => 'main_menu.stores'],
        ]);

        self::assertFalse($handler->supports($update, $context));

        $historyUpdate = TelegramUpdate::fromArray([
            'update_id' => 4,
            'message' => ['message_id' => 12, 'chat' => ['id' => 111], 'text' => 'main_menu.history'],
        ]);
        self::assertFalse($handler->supports($historyUpdate, $context));

        $addExpenseUpdate = TelegramUpdate::fromArray([
            'update_id' => 3,
            'message' => ['message_id' => 11, 'chat' => ['id' => 111], 'text' => 'main_menu.add_expense'],
        ]);
        self::assertFalse($handler->supports($addExpenseUpdate, $context));
    }
}
