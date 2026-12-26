<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow;

use App\Core\Application\CurrencyCatalog;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\InvitationId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\Interaction\UserInteractionStateRepositoryInterface;
use App\Expense\Application\ExpenseAuthorizationService;
use App\Expense\Application\ExpenseDraftService;
use App\Expense\Application\Draft\ExpenseDraftRepositoryInterface;
use App\Expense\Domain\Repository\ExpenseSaveAttemptRepositoryInterface;
use App\Family\Domain\Entity\Family;
use App\Family\Application\Query\GetJoinInvitationPreviewQuery;
use App\Family\Application\Query\JoinInvitationPreview;
use App\Family\Application\Command\CreateInvitationResult;
use App\Family\Application\Query\GetFamilySettingsQuery;
use App\Family\Application\Query\FamilySettingsView;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\FamilyCreation\FamilyProviderStep;
use App\Presentation\Telegram\Flow\FamilyCreationWizardHandler;
use App\Presentation\Telegram\Flow\FamilyInvitations\GetInvitationStatusLabel;
use App\Presentation\Telegram\Flow\FamilyInvitations\ListInvitationScreen;
use App\Presentation\Telegram\Flow\FamilyInvitationsFlowHandler;
use App\Presentation\Telegram\Flow\FamilyMembersFlowHandler;
use App\Presentation\Telegram\Flow\FamilyOnboardingFlowHandler;
use App\Presentation\Telegram\Flow\FamilySelectorFlowHandler;
use App\Presentation\Telegram\Flow\FamilySettings\FamilySettingsCurrencyStep;
use App\Presentation\Telegram\Flow\FamilySettings\FamilySettingsCurrencyOptions;
use App\Presentation\Telegram\Flow\FamilySettings\FamilySettingsNameStep;
use App\Presentation\Telegram\Flow\FamilySettings\FamilySettingsProviderStep;
use App\Presentation\Telegram\Flow\FamilySettings\FamilySettingsRenderer;
use App\Presentation\Telegram\Flow\FamilySettings\FamilySettingsTimezoneStep;
use App\Presentation\Telegram\Flow\FamilySettingsFlowHandler;
use App\Presentation\Telegram\Flow\Expense\AddExpenseStepRouter;
use App\Presentation\Telegram\Flow\Expense\ExpenseCardRenderer;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftCallbackData;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftCard;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftEntry;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftScreen;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftInteractionStateRepositoryInterface;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftReplyKeyboardUpdater;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use App\Presentation\Telegram\Flow\JoinFamilyFlowHandler;
use App\Presentation\Telegram\Flow\MainMenuFlowHandler;
use App\Presentation\Telegram\Flow\SettingsFlowHandler;
use App\Presentation\Telegram\Flow\SettingsMenuRenderer;
use App\Presentation\Telegram\Keyboard\ExchangeRateProviderOptions;
use App\Presentation\Telegram\Keyboard\FamilyCurrencySelectorKeyboard;
use App\Presentation\Telegram\Keyboard\InlineOptionSelector;
use App\Presentation\Telegram\Keyboard\MainMenuKeyboard;
use App\Presentation\Telegram\Keyboard\TimezoneOptions;
use App\Presentation\Telegram\Keyboard\TimezoneSelector;
use App\Presentation\Telegram\MapExceptionToTranslatableMessage;
use App\Tests\Support\Telegram\ExpenseSaveScreenFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class TelegramFlowHandlersTest extends TestCase
{
    private function createTranslator(): TranslatorInterface&LocaleAwareInterface
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(fn($key, $params = []) => $key);

        return new class ($translator) implements TranslatorInterface, LocaleAwareInterface {
            public function __construct(private TranslatorInterface&MockObject $mock) {}
            /** @param array<string|int, mixed> $parameters */
            #[\Override]
            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return $this->mock->trans($id, $parameters, $domain, $locale);
            }
            #[\Override]
            public function setLocale(string $locale): void {}
            #[\Override]
            public function getLocale(): string
            {
                return 'en';
            }
        };
    }

    public function testMainMenuFlowHandlerSendsWelcome(): void
    {
        $replyMarkup = null;
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->once())->method('sendMessage')->willReturnCallback(
            static function (int|string $chatId, string $text, ?array $markup) use (&$replyMarkup): array {
                self::assertSame(111, $chatId);
                self::assertStringContainsString('main_menu.welcome_text', $text);
                $replyMarkup = $markup;

                return [];
            },
        );

        $translator = $this->createTranslator();
        $mainMenuKb = new MainMenuKeyboard($translator);
        $messageBusDispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBusDispatcher->method('dispatchQuery')->willReturn(1);

        $handler = new MainMenuFlowHandler(
            $telegramClient,
            $mainMenuKb,
            $messageBusDispatcher,
            $translator,
            $this->createDraftService($this->createMock(ExpenseDraftRepositoryInterface::class)),
        );

        $user = new User(123456);
        $family = Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $context = new TelegramFamilyMemberContext(new TelegramUserContext($user, 'en', 123456, 111), FamilySettingsView::fromFamily($family));

        $update = TelegramUpdate::fromArray([
            'update_id' => 1,
            'message' => ['message_id' => 10, 'chat' => ['id' => 111], 'text' => '/start'],
        ]);

        $this->assertTrue($handler->supports($update, $context));
        $handler->handle($update, $context);

        self::assertSame($mainMenuKb->build(), $replyMarkup);
    }

    public function testMainMenuButtonOpensFullMenu(): void
    {
        $replyMarkup = null;
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects(self::once())->method('sendMessage')->willReturnCallback(
            static function (int|string $chatId, string $text, ?array $markup) use (&$replyMarkup): array {
                self::assertSame(111, $chatId);
                self::assertStringContainsString('main_menu.welcome_text', $text);
                $replyMarkup = $markup;

                return [];
            },
        );

        $translator = $this->createTranslator();
        $mainMenuKeyboard = new MainMenuKeyboard($translator);
        $messageBusDispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBusDispatcher->method('dispatchQuery')->willReturn(1);
        $handler = new MainMenuFlowHandler(
            $telegramClient,
            $mainMenuKeyboard,
            $messageBusDispatcher,
            $translator,
            $this->createDraftService($this->createMock(ExpenseDraftRepositoryInterface::class)),
        );

        $user = new User(123456);
        $family = Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $context = new TelegramFamilyMemberContext(new TelegramUserContext($user, 'en', 123456, 111), FamilySettingsView::fromFamily($family));
        $update = TelegramUpdate::fromArray([
            'update_id' => 2,
            'message' => ['message_id' => 11, 'chat' => ['id' => 111], 'text' => 'common.main_menu'],
        ]);

        self::assertTrue($handler->supports($update, $context));
        $handler->handle($update, $context);

        self::assertSame($mainMenuKeyboard->buildFull(), $replyMarkup);
    }

    public function testFamilyOnboardingFlowHandler(): void
    {
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->exactly(2))->method('sendMessage');

        $translator = $this->createTranslator();
        $handler = new FamilyOnboardingFlowHandler($telegramClient, $translator);

        $user = new User(123456);
        $context = new TelegramUserContext($user, 'en', 123456, 111);

        $update = TelegramUpdate::fromArray([
            'update_id' => 1,
            'message' => ['message_id' => 10, 'chat' => ['id' => 111], 'text' => '/start'],
        ]);

        $this->assertTrue($handler->supports($update, $context));
        $handler->handle($update, $context);

        $mainMenuCallback = TelegramUpdate::fromArray([
            'update_id' => 2,
            'callback_query' => [
                'id' => 'cb1',
                'data' => 'nav:main_menu',
                'message' => ['chat' => ['id' => 111]],
            ],
        ]);
        self::assertTrue($handler->supports($mainMenuCallback, $context));
        $handler->handle($mainMenuCallback, $context);
    }

    public function testFamilyCreationWizardStepByStep(): void
    {
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->atLeastOnce())->method('sendMessage');

        $stateRepo = $this->createMock(UserInteractionStateRepositoryInterface::class);
        $commandBus = $this->createMock(MessageBusDispatcherInterface::class);
        $translator = $this->createTranslator();
        $mainMenuKb = new MainMenuKeyboard($translator);

        $exceptionMapper = new MapExceptionToTranslatableMessage([]);
        $handler = new FamilyCreationWizardHandler(
            $telegramClient,
            $stateRepo,
            $commandBus,
            $mainMenuKb,
            new TimezoneSelector(new TimezoneOptions(), new InlineOptionSelector(), $translator),
            $translator,
            $exceptionMapper,
            new CurrencyCatalog(),
            new FamilyCurrencySelectorKeyboard($translator),
        );

        $user = new User(123456);
        $context = new TelegramUserContext($user, 'en', 123456, 111);

        $updateStart = TelegramUpdate::fromArray([
            'update_id' => 1,
            'callback_query' => ['id' => 'cb1', 'data' => 'family:create:start', 'message' => ['chat' => ['id' => 111]]],
        ]);

        $this->assertTrue($handler->supports($updateStart, $context));
        $handler->handle($updateStart, $context);
    }

    public function testFamilySelectorFlowHandler(): void
    {
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->once())->method('sendMessage');

        $messageBusDispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBusDispatcher->method('dispatchQuery')->willReturn([]);
        $translator = $this->createTranslator();
        $mainMenuKb = new MainMenuKeyboard($translator);
        $draftRepository = $this->createMock(ExpenseDraftRepositoryInterface::class);

        $handler = new FamilySelectorFlowHandler(
            $telegramClient,
            $messageBusDispatcher,
            $mainMenuKb,
            $translator,
            $this->createDraftService($draftRepository),
            $this->createExpenseDraftEntry($telegramClient, $draftRepository, $translator),
        );

        $user = new User(123456);
        $family = Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $context = new TelegramFamilyMemberContext(new TelegramUserContext($user, 'en', 123456, 111), FamilySettingsView::fromFamily($family));

        $update = TelegramUpdate::fromArray([
            'update_id' => 1,
            'message' => ['message_id' => 10, 'chat' => ['id' => 111], 'text' => '/switch'],
        ]);

        $this->assertTrue($handler->supports($update, $context));
        $handler->handle($update, $context);
    }

    public function testFamilyScopedMenuButtonOpensFamilySelectorWithoutActiveFamily(): void
    {
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects(self::once())
            ->method('sendMessage')
            ->with(111, 'family.onboarding.title' . "\n\n" . 'family.onboarding.text', self::anything());

        $messageBusDispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBusDispatcher->expects(self::once())->method('dispatchQuery')->willReturn([]);

        $translator = $this->createTranslator();
        $mainMenuKeyboard = new MainMenuKeyboard($translator);
        $draftRepository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $handler = new FamilySelectorFlowHandler(
            $telegramClient,
            $messageBusDispatcher,
            $mainMenuKeyboard,
            $translator,
            $this->createDraftService($draftRepository),
            $this->createExpenseDraftEntry($telegramClient, $draftRepository, $translator),
        );

        $user = new User(123456);
        $context = new TelegramUserContext($user, 'en', 123456, 111);
        $update = TelegramUpdate::fromArray([
            'update_id' => 1,
            'message' => [
                'message_id' => 10,
                'chat' => ['id' => 111],
                'text' => 'main_menu.stores',
            ],
        ]);

        self::assertTrue($handler->supports($update, $context));
        $handler->handle($update, $context);

        $addExpenseUpdate = TelegramUpdate::fromArray([
            'update_id' => 2,
            'message' => ['message_id' => 11, 'chat' => ['id' => 111], 'text' => '/add'],
        ]);
        self::assertTrue($handler->supports($addExpenseUpdate, $context));

        $family = Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $familyContext = new TelegramFamilyMemberContext($context, FamilySettingsView::fromFamily($family));
        self::assertFalse($handler->supports($update, $familyContext));
    }

    public function testFamilyMembersFlowHandler(): void
    {
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->once())->method('sendMessage');

        $messageBusDispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBusDispatcher->method('dispatchQuery')->willReturn([]);

        $translator = $this->createTranslator();

        $handler = new FamilyMembersFlowHandler($telegramClient, $messageBusDispatcher, $translator);

        $user = new User(123456);
        $family = Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $context = new TelegramFamilyMemberContext(new TelegramUserContext($user, 'en', 123456, 111), FamilySettingsView::fromFamily($family));

        $update = TelegramUpdate::fromArray([
            'update_id' => 1,
            'callback_query' => ['id' => 'cb1', 'data' => 'family:members', 'message' => ['chat' => ['id' => 111]]],
        ]);

        $this->assertTrue($handler->supports($update, $context));
        $handler->handle($update, $context);
    }

    public function testFamilyInvitationsFlowHandler(): void
    {
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->once())->method('sendMessage');

        $family = Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $messageBusDispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBusDispatcher->method('dispatchCommand')->willReturn(
            new CreateInvitationResult(InvitationId::generate(), 'plain_123', 1),
        );
        $messageBusDispatcher->method('dispatchQuery')->willReturn([]);

        $translator = $this->createTranslator();

        $listScreen = new ListInvitationScreen(
            $messageBusDispatcher,
            new GetInvitationStatusLabel($translator),
            $telegramClient,
            $translator,
        );
        $handler = new FamilyInvitationsFlowHandler(
            $telegramClient,
            $messageBusDispatcher,
            $listScreen,
            new GetInvitationStatusLabel($translator),
            $translator,
            'test_bot',
        );

        $user = new User(123456);
        $context = new TelegramFamilyMemberContext(new TelegramUserContext($user, 'en', 123456, 111), FamilySettingsView::fromFamily($family));

        $update = TelegramUpdate::fromArray([
            'update_id' => 1,
            'callback_query' => ['id' => 'cb1', 'data' => 'family:invite:create', 'message' => ['chat' => ['id' => 111]]],
        ]);

        $this->assertTrue($handler->supports($update, $context));
        $handler->handle($update, $context);
    }

    public function testJoinFamilyFlowHandler(): void
    {
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->once())->method('sendMessage');

        $translator = $this->createTranslator();
        $mainMenuKb = new MainMenuKeyboard($translator);

        $family = Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $user = new User(123456);
        $token = 'valid_tok';

        $messageBusDispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBusDispatcher->expects(self::once())
            ->method('dispatchQuery')
            ->with(self::callback(
                static fn(GetJoinInvitationPreviewQuery $query): bool => $query->token === $token
                    && $query->userId->equals($user->getId()),
            ))
            ->willReturn(new JoinInvitationPreview($family->getId(), (string) $family->getName(), false));
        $messageBusDispatcher->expects(self::never())->method('dispatchCommand');

        $handler = new JoinFamilyFlowHandler(
            $telegramClient,
            $messageBusDispatcher,
            $mainMenuKb,
            $translator,
        );

        $context = new TelegramUserContext($user, 'en', 123456, 111);

        $update = TelegramUpdate::fromArray([
            'update_id' => 1,
            'message' => ['message_id' => 10, 'chat' => ['id' => 111], 'text' => '/start invite_' . $token],
        ]);

        $this->assertTrue($handler->supports($update, $context));
        $handler->handle($update, $context);
    }

    public function testSettingsFlowHandler(): void
    {
        $messages = [];
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->once())
            ->method('sendMessage')
            ->willReturnCallback(function ($chatId, $text, $replyMarkup) use (&$messages): array {
                $messages[] = ['text' => $text, 'reply_markup' => $replyMarkup];
                return [];
            });

        $commandBus = $this->createMock(MessageBusDispatcherInterface::class);
        $stateRepo = $this->createMock(UserInteractionStateRepositoryInterface::class);
        $translator = $this->createTranslator();

        $handler = $this->createFamilySettingsFlowHandler(
            $telegramClient,
            $commandBus,
            $stateRepo,
            $translator,
        );

        $user = new User(123456);
        $family = Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $context = new TelegramFamilyMemberContext(new TelegramUserContext($user, 'en', 123456, 111), FamilySettingsView::fromFamily($family));

        $update = TelegramUpdate::fromArray([
            'update_id' => 1,
            'message' => ['message_id' => 10, 'chat' => ['id' => 111], 'text' => 'main_menu.settings'],
        ]);

        $this->assertTrue($handler->supports($update, $context));
        $handler->handle($update, $context);

        self::assertStringContainsString('settings.title', $messages[0]['text']);
        self::assertArrayHasKey('inline_keyboard', $messages[0]['reply_markup']);
    }

    public function testSettingsProviderSelectorDoesNotOfferManualAsAProvider(): void
    {
        $messages = [];
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->once())
            ->method('sendMessage')
            ->willReturnCallback(function ($chatId, $text, $replyMarkup) use (&$messages): array {
                $messages[] = ['text' => $text, 'reply_markup' => $replyMarkup];
                return [];
            });

        $translator = $this->createTranslator();
        $handler = $this->createFamilySettingsFlowHandler(
            $telegramClient,
            $this->createMock(MessageBusDispatcherInterface::class),
            $this->createMock(UserInteractionStateRepositoryInterface::class),
            $translator,
        );

        $family = Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $context = new TelegramFamilyMemberContext(new TelegramUserContext(new User(123456), 'en', 123456, 111), FamilySettingsView::fromFamily($family));
        $update = TelegramUpdate::fromArray([
            'update_id' => 1,
            'callback_query' => [
                'id' => 'cb1',
                'data' => 'settings:family:edit:provider',
                'message' => ['chat' => ['id' => 111]],
            ],
        ]);

        $handler->handle($update, $context);

        $buttons = $messages[0]['reply_markup']['inline_keyboard'];
        $callbacks = array_map(
            static fn(array $button): string => $button['callback_data'],
            array_merge(...$buttons),
        );

        $expectedCallbacks = array_map(
            static fn($provider): string => CallbackActions::SETTINGS_FAMILY_SET_PROVIDER_PREFIX . $provider->id,
            ExchangeRateProviderOptions::page(0),
        );
        array_unshift($expectedCallbacks, CallbackActions::SETTINGS_FAMILY_SET_PROVIDER_NONE);
        $expectedCallbacks[] = CallbackActions::SETTINGS_FAMILY_PROVIDER_PAGE_PREFIX . '1';
        $expectedCallbacks[] = CallbackActions::SETTINGS_FAMILY_VIEW;

        self::assertSame($expectedCallbacks, $callbacks);
    }

    public function testSettingsProviderSelectorCanNavigateToNextPage(): void
    {
        $messages = [];
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects(self::once())
            ->method('sendMessage')
            ->willReturnCallback(function ($chatId, $text, $replyMarkup) use (&$messages): array {
                $messages[] = ['text' => $text, 'reply_markup' => $replyMarkup];

                return [];
            });
        $translator = $this->createTranslator();
        $handler = $this->createFamilySettingsFlowHandler(
            $telegramClient,
            $this->createMock(MessageBusDispatcherInterface::class),
            $this->createMock(UserInteractionStateRepositoryInterface::class),
            $translator,
        );
        $family = Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $context = new TelegramFamilyMemberContext(new TelegramUserContext(new User(123456), 'en', 123456, 111), FamilySettingsView::fromFamily($family));
        $update = TelegramUpdate::fromArray([
            'update_id' => 1,
            'callback_query' => [
                'id' => 'cb1',
                'data' => CallbackActions::SETTINGS_FAMILY_PROVIDER_PAGE_PREFIX . '1',
                'message' => ['chat' => ['id' => 111]],
            ],
        ]);

        $handler->handle($update, $context, new UserInteractionState(123456, 'settings_family_edit', 'provider', []));

        $keyboard = $messages[0]['reply_markup']['inline_keyboard'];
        $callbacks = array_map(static fn(array $button): string => $button['callback_data'], array_merge(...$keyboard));
        $expectedProvider = ExchangeRateProviderOptions::page(1)[0];

        self::assertStringContainsString('selector.page', $messages[0]['text']);
        self::assertSame(CallbackActions::SETTINGS_FAMILY_SET_PROVIDER_NONE, $callbacks[0]);
        self::assertSame(CallbackActions::SETTINGS_FAMILY_SET_PROVIDER_PREFIX . $expectedProvider->id, $callbacks[1]);
        self::assertSame(CallbackActions::SETTINGS_FAMILY_PROVIDER_PAGE_PREFIX . '0', $callbacks[11]);
        self::assertSame(CallbackActions::SETTINGS_FAMILY_PROVIDER_PAGE_PREFIX . '2', $callbacks[12]);
        self::assertSame(CallbackActions::SETTINGS_FAMILY_VIEW, $callbacks[13]);
    }

    public function testFamilyCreationProviderSelectorCanNavigateToNextPage(): void
    {
        $messages = [];
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects(self::once())
            ->method('sendMessage')
            ->willReturnCallback(function ($chatId, $text, $replyMarkup) use (&$messages): array {
                $messages[] = ['text' => $text, 'reply_markup' => $replyMarkup];

                return [];
            });
        $translator = $this->createTranslator();
        $providerStep = new FamilyProviderStep($telegramClient, $translator);
        $context = new TelegramUserContext(new User(123456), 'en', 123456, 111);
        $update = TelegramUpdate::fromArray([
            'update_id' => 1,
            'callback_query' => [
                'id' => 'cb1',
                'data' => CallbackActions::FAMILY_CREATE_PROVIDER_PAGE_PREFIX . '1',
                'message' => ['chat' => ['id' => 111]],
            ],
        ]);

        $providerStep->handle($update, $context, new UserInteractionState(123456, 'family_create', 'provider', []));

        $keyboard = $messages[0]['reply_markup']['inline_keyboard'];
        $callbacks = array_map(static fn(array $button): string => $button['callback_data'], array_merge(...$keyboard));
        $expectedProvider = ExchangeRateProviderOptions::page(1)[0];

        self::assertStringContainsString('selector.page', $messages[0]['text']);
        self::assertSame(CallbackActions::FAMILY_CREATE_PROVIDER_NONE, $callbacks[0]);
        self::assertSame(CallbackActions::FAMILY_CREATE_PROVIDER_PREFIX . $expectedProvider->id, $callbacks[1]);
        self::assertSame(CallbackActions::FAMILY_CREATE_PROVIDER_PAGE_PREFIX . '0', $callbacks[11]);
        self::assertSame(CallbackActions::FAMILY_CREATE_PROVIDER_PAGE_PREFIX . '2', $callbacks[12]);
        self::assertSame(CallbackActions::FAMILY_CREATE_CANCEL, $callbacks[13]);
    }

    public function testSettingsFlowRejectsManualAsAnExchangeRateProvider(): void
    {
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->once())
            ->method('sendMessage')
            ->with(111, 'settings.unsupported_provider', $this->anything());

        $translator = $this->createTranslator();
        $handler = $this->createFamilySettingsFlowHandler(
            $telegramClient,
            $this->createMock(MessageBusDispatcherInterface::class),
            $this->createMock(UserInteractionStateRepositoryInterface::class),
            $translator,
        );

        $family = Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $context = new TelegramFamilyMemberContext(new TelegramUserContext(new User(123456), 'en', 123456, 111), FamilySettingsView::fromFamily($family));
        $update = TelegramUpdate::fromArray([
            'update_id' => 1,
            'callback_query' => [
                'id' => 'cb1',
                'data' => 'settings:family:set:provider:manual',
                'message' => ['chat' => ['id' => 111]],
            ],
        ]);

        $handler->handle($update, $context);
    }

    public function testFamilyCreationRejectsManualAsAnExchangeRateProvider(): void
    {
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->once())
            ->method('sendMessage')
            ->with(111, 'family.create.unsupported_provider', $this->anything());

        $stateRepo = $this->createMock(UserInteractionStateRepositoryInterface::class);
        $stateRepo->expects($this->never())->method('get');
        $stateRepo->expects($this->never())->method('set');

        $commandBus = $this->createMock(MessageBusDispatcherInterface::class);
        $translator = $this->createTranslator();
        $exceptionMapper = new MapExceptionToTranslatableMessage([]);
        $handler = new FamilyCreationWizardHandler(
            $telegramClient,
            $stateRepo,
            $commandBus,
            new MainMenuKeyboard($translator),
            new TimezoneSelector(new TimezoneOptions(), new InlineOptionSelector(), $translator),
            $translator,
            $exceptionMapper,
            new CurrencyCatalog(),
            new FamilyCurrencySelectorKeyboard($translator),
        );

        $context = new TelegramUserContext(new User(123456), 'en', 123456, 111);
        $update = TelegramUpdate::fromArray([
            'update_id' => 1,
            'callback_query' => [
                'id' => 'cb1',
                'data' => 'family:create:provider:manual',
                'message' => ['chat' => ['id' => 111]],
            ],
        ]);

        $handler->handle($update, $context, new UserInteractionState(123456, 'family_create', 'provider', []));
    }

    public function testLanguageSelectorUsesTheFourSupportedLanguagesWithoutSearch(): void
    {
        $messages = [];
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->once())
            ->method('sendMessage')
            ->willReturnCallback(function ($chatId, $text, $replyMarkup) use (&$messages): array {
                $messages[] = ['text' => $text, 'reply_markup' => $replyMarkup];
                return [];
            });

        $stateRepo = $this->createMock(UserInteractionStateRepositoryInterface::class);

        $handler = new SettingsFlowHandler(
            $telegramClient,
            $this->createMock(MessageBusDispatcherInterface::class),
            $stateRepo,
            $this->createTranslator(),
            $this->createTranslator(),
            new SettingsMenuRenderer($telegramClient, $this->createTranslator()),
            new MainMenuKeyboard($this->createTranslator()),
            $this->createDraftService($this->createMock(ExpenseDraftRepositoryInterface::class)),
        );

        $user = new User(123456);
        $context = new TelegramUserContext($user, 'en', 123456, 111);
        $languageCallback = TelegramUpdate::fromArray([
            'update_id' => 1,
            'callback_query' => ['id' => 'cb1', 'data' => 'settings:lang:select', 'message' => ['chat' => ['id' => 111]]],
        ]);

        $handler->handle($languageCallback, $context);

        $buttons = $messages[0]['reply_markup']['inline_keyboard'];
        $this->assertCount(5, $buttons);
        $this->assertIsArray($buttons);
        $this->assertSame('settings:lang:set:en', $buttons[0][0]['callback_data']);
        $this->assertSame('settings:lang:set:uk', $buttons[1][0]['callback_data']);
        $this->assertSame('settings:lang:set:pl', $buttons[2][0]['callback_data']);
        $this->assertSame('settings:lang:set:ru', $buttons[3][0]['callback_data']);
        $this->assertSame('settings:main', $buttons[4][0]['callback_data']);
    }

    public function testChangingLanguageRefreshesMainMenuKeyboard(): void
    {
        $messages = [];
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects(self::once())->method('answerCallbackQuery')->with('cb1');
        $telegramClient->expects(self::exactly(2))
            ->method('sendMessage')
            ->willReturnCallback(function ($chatId, $text, $replyMarkup) use (&$messages): array {
                $messages[] = ['chat_id' => $chatId, 'text' => $text, 'reply_markup' => $replyMarkup];

                return [];
            });

        $user = new User(123456);
        $messageBusDispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBusDispatcher->expects(self::once())
            ->method('dispatchCommand')
            ->with(self::callback(static fn($command): bool => $command->language === 'uk'))
            ->willReturn(null);

        $messageBusDispatcher->expects(self::never())->method('dispatchQuery');

        $stateRepository = $this->createMock(UserInteractionStateRepositoryInterface::class);
        $stateRepository->expects(self::once())->method('clear')->with(123456);

        $translator = $this->createTranslator();
        $localeAwareTranslator = $this->createMock(LocaleAwareInterface::class);
        $localeAwareTranslator->expects(self::once())->method('setLocale')->with('uk');
        $mainMenuKeyboard = new MainMenuKeyboard($translator);
        $handler = new SettingsFlowHandler(
            $telegramClient,
            $messageBusDispatcher,
            $stateRepository,
            $translator,
            $localeAwareTranslator,
            new SettingsMenuRenderer($telegramClient, $translator),
            $mainMenuKeyboard,
            $this->createDraftService($this->createMock(ExpenseDraftRepositoryInterface::class)),
        );

        $context = new TelegramUserContext($user, 'en', 123456, 111);
        $update = TelegramUpdate::fromArray([
            'update_id' => 1,
            'callback_query' => [
                'id' => 'cb1',
                'data' => 'settings:lang:set:uk',
                'message' => ['chat' => ['id' => 111]],
            ],
        ]);

        $handler->handle($update, $context);

        self::assertSame('settings.lang_changed', $messages[0]['text']);
        self::assertSame($mainMenuKeyboard->build(), $messages[0]['reply_markup']);
        self::assertStringStartsWith('settings.title', $messages[1]['text']);
    }

    public function testSettingsMenuPlacesCreateFamilyBelowFamilySettings(): void
    {
        $replyMarkup = null;
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects(self::once())
            ->method('sendMessage')
            ->willReturnCallback(static function ($chatId, $text, $markup) use (&$replyMarkup): array {
                $replyMarkup = $markup;

                return [];
            });

        $translator = $this->createTranslator();
        $family = Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $context = new TelegramFamilyMemberContext(
            new TelegramUserContext(new User(123456), 'en', 123456, 111),
            FamilySettingsView::fromFamily($family),
        );

        (new SettingsMenuRenderer($telegramClient, $translator))->render($context);

        self::assertIsArray($replyMarkup);
        self::assertSame([
            ['text' => 'settings.change_lang_btn', 'callback_data' => CallbackActions::SETTINGS_LANG_SELECT],
            ['text' => 'settings.family_settings_btn', 'callback_data' => CallbackActions::SETTINGS_FAMILY_VIEW],
            ['text' => 'family.onboarding.create_family_btn', 'callback_data' => CallbackActions::FAMILY_CREATE_START],
            ['text' => 'common.main_menu', 'callback_data' => CallbackActions::NAV_MAIN_MENU],
        ], array_merge(...$replyMarkup['inline_keyboard']));
    }

    public function testSettingsTimezoneSelectorCanSearchByIanaIdentifier(): void
    {
        $messages = [];
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->exactly(2))
            ->method('sendMessage')
            ->willReturnCallback(function ($chatId, $text, $replyMarkup) use (&$messages): array {
                $messages[] = ['text' => $text, 'reply_markup' => $replyMarkup];
                return [];
            });

        $stateRepo = $this->createMock(UserInteractionStateRepositoryInterface::class);
        $stateRepo->expects($this->never())->method('get');
        $savedStates = [];
        $stateRepo->expects($this->exactly(2))->method('set')->willReturnCallback(
            static function (UserInteractionState $state) use (&$savedStates): void {
                $savedStates[] = $state;
            },
        );

        $translator = $this->createTranslator();
        $handler = $this->createFamilySettingsFlowHandler(
            $telegramClient,
            $this->createMock(MessageBusDispatcherInterface::class),
            $stateRepo,
            $translator,
        );

        $family = Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $context = new TelegramFamilyMemberContext(new TelegramUserContext(new User(123456), 'en', 123456, 111), FamilySettingsView::fromFamily($family));
        $searchCallback = TelegramUpdate::fromArray([
            'update_id' => 1,
            'callback_query' => ['id' => 'cb1', 'data' => 'settings:family:timezone:search', 'message' => ['chat' => ['id' => 111]]],
        ]);
        $searchText = TelegramUpdate::fromArray([
            'update_id' => 2,
            'message' => ['message_id' => 11, 'chat' => ['id' => 111], 'text' => 'America/New_York'],
        ]);

        $handler->handle(
            $searchCallback,
            $context,
            new UserInteractionState(123456, 'settings_timezone_selector', 'select', ['query' => '', 'page' => 0]),
        );
        $handler->handle($searchText, $context, $savedStates[0]);

        $buttons = $messages[1]['reply_markup']['inline_keyboard'];
        $this->assertSame('America/New_York', $buttons[2][0]['text']);
        $this->assertSame('settings:family:timezone:set:America/New_York', $buttons[2][0]['callback_data']);
    }

    public function testFamilyCreationTimezoneSelectorCanSearchByIanaIdentifier(): void
    {
        $messages = [];
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->exactly(2))
            ->method('sendMessage')
            ->willReturnCallback(function ($chatId, $text, $replyMarkup) use (&$messages): array {
                $messages[] = ['text' => $text, 'reply_markup' => $replyMarkup];
                return [];
            });

        $stateRepo = $this->createMock(UserInteractionStateRepositoryInterface::class);
        $stateRepo->expects($this->never())->method('get');
        $savedStates = [];
        $stateRepo->expects($this->exactly(2))->method('set')->willReturnCallback(
            static function (UserInteractionState $state) use (&$savedStates): void {
                $savedStates[] = $state;
            },
        );

        $commandBus = $this->createMock(MessageBusDispatcherInterface::class);
        $translator = $this->createTranslator();
        $exceptionMapper = new MapExceptionToTranslatableMessage([]);
        $handler = new FamilyCreationWizardHandler(
            $telegramClient,
            $stateRepo,
            $commandBus,
            new MainMenuKeyboard($translator),
            new TimezoneSelector(new TimezoneOptions(), new InlineOptionSelector(), $translator),
            $translator,
            $exceptionMapper,
            new CurrencyCatalog(),
            new FamilyCurrencySelectorKeyboard($translator),
        );

        $context = new TelegramUserContext(new User(123456), 'en', 123456, 111);
        $searchCallback = TelegramUpdate::fromArray([
            'update_id' => 1,
            'callback_query' => ['id' => 'cb1', 'data' => 'family:create:timezone:search', 'message' => ['chat' => ['id' => 111]]],
        ]);
        $searchText = TelegramUpdate::fromArray([
            'update_id' => 2,
            'message' => ['message_id' => 11, 'chat' => ['id' => 111], 'text' => 'America/New_York'],
        ]);

        $handler->handle(
            $searchCallback,
            $context,
            new UserInteractionState(123456, 'family_create', 'timezone', ['name' => 'Smiths']),
        );
        $handler->handle($searchText, $context, $savedStates[0]);

        $buttons = $messages[1]['reply_markup']['inline_keyboard'];
        $this->assertSame('America/New_York', $buttons[2][0]['text']);
        $this->assertSame('family:create:timezone:set:America/New_York', $buttons[2][0]['callback_data']);
    }

    private function createExpenseDraftEntry(
        TelegramApiClientInterface $telegramClient,
        ExpenseDraftRepositoryInterface $draftRepository,
        TranslatorInterface $translator,
    ): ExpenseDraftEntry {
        $draftService = $this->createDraftService($draftRepository);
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

    private function createFamilySettingsFlowHandler(
        TelegramApiClientInterface&MockObject $telegramClient,
        MessageBusDispatcherInterface&MockObject $messageBus,
        UserInteractionStateRepositoryInterface&MockObject $stateRepo,
        LocaleAwareInterface&TranslatorInterface $translator,
    ): FamilySettingsFlowHandler {
        $exceptionMapper = new MapExceptionToTranslatableMessage([]);
        $messageBus->method('dispatchQuery')->willReturnCallback(static fn(object $query): mixed => match (true) {
            $query instanceof GetFamilySettingsQuery => new FamilySettingsView(
                FamilyId::generate(),
                'Smiths',
                'UTC',
                'USD',
                'USD',
                null,
                null,
            ),
            default => null,
        });
        $familySettingsRenderer = new FamilySettingsRenderer($telegramClient, $messageBus, $translator);

        return new FamilySettingsFlowHandler(
            $telegramClient,
            new FamilySettingsNameStep(
                $telegramClient,
                $messageBus,
                $stateRepo,
                $translator,
                $exceptionMapper,
                $familySettingsRenderer,
            ),
            new FamilySettingsTimezoneStep(
                $telegramClient,
                $messageBus,
                $stateRepo,
                new TimezoneSelector(new TimezoneOptions(), new InlineOptionSelector(), $translator),
                $translator,
            ),
            new FamilySettingsCurrencyStep(
                $telegramClient,
                $messageBus,
                $translator,
                $familySettingsRenderer,
                new FamilySettingsCurrencyOptions(new CurrencyCatalog(), $messageBus),
                new FamilyCurrencySelectorKeyboard($translator),
            ),
            new FamilySettingsProviderStep(
                $telegramClient,
                $messageBus,
                $translator,
                $familySettingsRenderer,
            ),
            $stateRepo,
            $translator,
            $familySettingsRenderer,
            new SettingsMenuRenderer($telegramClient, $translator),
        );
    }
}
