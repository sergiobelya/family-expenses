<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\Interaction\UserInteractionStateRepositoryInterface;
use App\Family\Domain\Entity\Family;
use App\Family\Application\Query\FamilySettingsView;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\Context\TelegramUserContextResolver;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\FamilyContextFlowHandlerInterface;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportFlowHandlerInterface;
use App\Presentation\Telegram\Flow\TelegramUpdateRouter;
use App\Presentation\Telegram\Flow\UserContextFlowHandlerInterface;
use App\Presentation\Telegram\Keyboard\MainMenuKeyboard;
use App\Presentation\Telegram\MapExceptionToTranslatableMessage;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class TelegramUpdateRouterTest extends TestCase
{
    public function testMainMenuButtonClearsActiveFlowBeforeRouting(): void
    {
        $context = new TelegramUserContext(new User(123456), 'en', 123456, 111);
        $contextResolver = $this->createMock(TelegramUserContextResolver::class);
        $contextResolver->method('resolve')->willReturn($context);

        $events = [];
        $stateRepository = $this->createMock(UserInteractionStateRepositoryInterface::class);
        $stateRepository->expects(self::once())
            ->method('clear')
            ->with(123456)
            ->willReturnCallback(static function () use (&$events): void {
                $events[] = 'clear';
            });
        $stateRepository->expects(self::once())
            ->method('get')
            ->with(123456)
            ->willReturnCallback(static function () use (&$events): null {
                $events[] = 'get';

                return null;
            });

        $handler = $this->createMock(UserContextFlowHandlerInterface::class);
        $handler->expects(self::once())
            ->method('supports')
            ->willReturnCallback(static function (
                TelegramUpdate $update,
                TelegramUserContext $context,
                ?UserInteractionState $state,
            ) use (&$events): bool {
                $events[] = 'supports';
                self::assertNull($state);

                return true;
            });
        $handler->expects(self::once())
            ->method('handle')
            ->willReturnCallback(static function (
                TelegramUpdate $update,
                TelegramUserContext $context,
                ?UserInteractionState $state,
            ) use (&$events): void {
                $events[] = 'handle';
                self::assertNull($state);
            });

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $key, array $params = []): string => $key);
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $exceptionToTranslation = new MapExceptionToTranslatableMessage([]);
        $logger = $this->createMock(LoggerInterface::class);
        $router = new TelegramUpdateRouter(
            $contextResolver,
            $stateRepository,
            new MainMenuKeyboard($translator),
            $telegramClient,
            $exceptionToTranslation,
            $translator,
            $logger,
            [$handler],
        );

        $router->route(TelegramUpdate::fromArray([
            'update_id' => 1,
            'message' => [
                'message_id' => 10,
                'chat' => ['id' => 111],
                'text' => 'main_menu.settings',
            ],
        ]));

        self::assertSame(['clear', 'get', 'supports', 'handle'], $events);
    }

    public function testOrdinaryTextDoesNotClearActiveFlow(): void
    {
        $context = new TelegramUserContext(new User(123456), 'en', 123456, 111);
        $contextResolver = $this->createMock(TelegramUserContextResolver::class);
        $contextResolver->method('resolve')->willReturn($context);

        $stateRepository = $this->createMock(UserInteractionStateRepositoryInterface::class);
        $stateRepository->expects(self::never())->method('clear');
        $state = new UserInteractionState(123456, 'family_create', 'name');
        $stateRepository->expects(self::once())->method('get')->with(123456)->willReturn($state);

        $handler = $this->createMock(UserContextFlowHandlerInterface::class);
        $handler->expects(self::once())->method('supports')->willReturnCallback(
            static function (
                TelegramUpdate $update,
                TelegramUserContext $context,
                ?UserInteractionState $receivedState,
            ) use ($state): bool {
                self::assertSame($state, $receivedState);

                return true;
            },
        );
        $handler->expects(self::once())->method('handle')->willReturnCallback(
            static function (
                TelegramUpdate $update,
                TelegramUserContext $context,
                ?UserInteractionState $receivedState,
            ) use ($state): void {
                self::assertSame($state, $receivedState);
            },
        );

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $key, array $params = []): string => $key);
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $exceptionToTranslation = new MapExceptionToTranslatableMessage([]);
        $logger = $this->createMock(LoggerInterface::class);
        $router = new TelegramUpdateRouter(
            $contextResolver,
            $stateRepository,
            new MainMenuKeyboard($translator),
            $telegramClient,
            $exceptionToTranslation,
            $translator,
            $logger,
            [$handler],
        );

        $router->route(TelegramUpdate::fromArray([
            'update_id' => 2,
            'message' => [
                'message_id' => 11,
                'chat' => ['id' => 111],
                'text' => 'family name input',
            ],
        ]));
    }

    public function testRouterPassesOneStateSnapshotThroughSupportsUntilAHandlerMatches(): void
    {
        $family = Family::create(
            'Smith Family',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('USD'),
            CurrencyCode::fromString('USD'),
        );
        $context = new TelegramFamilyMemberContext(
            new TelegramUserContext(new User(123456), 'en', 123456, 111),
            FamilySettingsView::fromFamily($family),
        );
        $contextResolver = $this->createMock(TelegramUserContextResolver::class);
        $contextResolver->method('resolve')->willReturn($context);
        $stateRepository = $this->createMock(UserInteractionStateRepositoryInterface::class);
        $stateRepository->expects(self::never())->method('clear');
        $state = new UserInteractionState(123456, 'catalog', 'search');
        $stateRepository->expects(self::once())->method('get')->with(123456)->willReturn($state);

        $firstHandler = $this->createMock(FamilyContextFlowHandlerInterface::class);
        $firstHandler->expects(self::once())->method('supports')->willReturnCallback(
            static function (
                TelegramUpdate $update,
                TelegramUserContext $context,
                ?UserInteractionState $receivedState,
            ) use ($state): bool {
                self::assertSame($state, $receivedState);

                return false;
            },
        );
        $firstHandler->expects(self::never())->method('handle');

        $handler = $this->createMock(ExpenseReportFlowHandlerInterface::class);
        $handler->expects(self::once())->method('supports')->willReturnCallback(
            static function (
                TelegramUpdate $update,
                TelegramUserContext $context,
                ?UserInteractionState $receivedState,
            ) use ($state): bool {
                self::assertSame($state, $receivedState);

                return true;
            },
        );
        $handler->expects(self::once())->method('handle')->willReturnCallback(
            static function (
                TelegramUpdate $update,
                TelegramFamilyMemberContext $context,
                ?UserInteractionState $receivedState,
            ) use ($state): void {
                self::assertSame($state, $receivedState);
            },
        );

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $key, array $params = []): string => $key);
        $router = new TelegramUpdateRouter(
            $contextResolver,
            $stateRepository,
            new MainMenuKeyboard($translator),
            $this->createMock(TelegramApiClientInterface::class),
            new MapExceptionToTranslatableMessage([]),
            $translator,
            $this->createMock(LoggerInterface::class),
            [$firstHandler, $handler],
        );

        $router->route(TelegramUpdate::fromArray([
            'update_id' => 4,
            'message' => [
                'message_id' => 13,
                'chat' => ['id' => 111],
                'text' => 'date input',
            ],
        ]));
    }

    public function testFullMenuReportCallbackUsesTheCurrentUserLocale(): void
    {
        $user = new User(123456);
        $family = Family::create('Smith Family', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $context = new TelegramFamilyMemberContext(
            new TelegramUserContext($user, 'uk', 123456, 111),
            FamilySettingsView::fromFamily($family),
        );
        $contextResolver = $this->createMock(TelegramUserContextResolver::class);
        $contextResolver->method('resolve')->willReturn($context);
        $stateRepository = $this->createMock(UserInteractionStateRepositoryInterface::class);
        $stateRepository->expects(self::once())->method('clear')->with(123456);
        $stateRepository->expects(self::once())->method('get')->with(123456)->willReturn(null);

        $handler = $this->createMock(FamilyContextFlowHandlerInterface::class);
        $handler->expects(self::once())->method('supports')->willReturnCallback(
            static function (TelegramUpdate $update): bool {
                self::assertSame('Звіти', $update->text);
                self::assertNull($update->callbackData);
                self::assertNull($update->callbackQueryId);

                return true;
            },
        );
        $handler->expects(self::once())->method('handle')->willReturnCallback(
            static function (TelegramUpdate $update): void {
                self::assertSame('Звіти', $update->text);
                self::assertNull($update->callbackData);
                self::assertNull($update->callbackQueryId);
            },
        );

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn(string $key, array $params = [], ?string $domain = null, ?string $locale = null): string
                => $key === 'main_menu.reports' && $locale === 'uk' ? 'Звіти' : $key,
        );
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects(self::once())->method('answerCallbackQuery')->with('menu-callback');
        $router = new TelegramUpdateRouter(
            $contextResolver,
            $stateRepository,
            new MainMenuKeyboard($translator),
            $telegramClient,
            new MapExceptionToTranslatableMessage([]),
            $translator,
            $this->createMock(LoggerInterface::class),
            [$handler],
        );

        $router->route(TelegramUpdate::fromArray([
            'update_id' => 10,
            'callback_query' => [
                'id' => 'menu-callback',
                'data' => 'menu:reports',
                'from' => ['id' => 123456],
                'message' => ['message_id' => 20, 'chat' => ['id' => 111]],
            ],
        ]));
    }


    public function testFamilyHandlerIsSkippedBeforeSupportsWhenContextHasNoFamily(): void
    {
        $context = new TelegramUserContext(new User(123456), 'en', 123456, 111);
        $contextResolver = $this->createMock(TelegramUserContextResolver::class);
        $contextResolver->method('resolve')->willReturn($context);

        $stateRepository = $this->createMock(UserInteractionStateRepositoryInterface::class);
        $stateRepository->expects(self::never())->method('clear');
        $stateRepository->expects(self::once())->method('get')->with(123456)->willReturn(null);

        $familyHandler = $this->createMock(FamilyContextFlowHandlerInterface::class);
        $familyHandler->expects(self::never())->method('supports');
        $familyHandler->expects(self::never())->method('handle');

        $userHandler = $this->createMock(UserContextFlowHandlerInterface::class);
        $userHandler->expects(self::once())->method('supports')->willReturn(true);
        $userHandler->expects(self::once())->method('handle');

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $key, array $params = []): string => $key);
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $exceptionToTranslation = new MapExceptionToTranslatableMessage([]);
        $logger = $this->createMock(LoggerInterface::class);
        $router = new TelegramUpdateRouter(
            $contextResolver,
            $stateRepository,
            new MainMenuKeyboard($translator),
            $telegramClient,
            $exceptionToTranslation,
            $translator,
            $logger,
            [$familyHandler, $userHandler],
        );

        $router->route(TelegramUpdate::fromArray([
            'update_id' => 3,
            'message' => [
                'message_id' => 12,
                'chat' => ['id' => 111],
                'text' => 'family name input',
            ],
        ]));
    }
}
