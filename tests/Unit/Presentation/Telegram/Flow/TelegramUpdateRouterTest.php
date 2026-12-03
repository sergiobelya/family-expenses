<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow;

use App\Core\Infrastructure\Persistence\Redis\UserInteractionStateRepository;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\Context\TelegramUserContextResolver;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\FamilyContextFlowHandlerInterface;
use App\Presentation\Telegram\Flow\InterceptingFamilyContextFlowHandlerInterface;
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
        $stateRepository = $this->createMock(UserInteractionStateRepository::class);
        $stateRepository->expects(self::once())
            ->method('clear')
            ->with(123456)
            ->willReturnCallback(static function () use (&$events): void {
                $events[] = 'clear';
            });

        $handler = $this->createMock(UserContextFlowHandlerInterface::class);
        $handler->expects(self::once())
            ->method('supports')
            ->willReturnCallback(static function () use (&$events): bool {
                $events[] = 'supports';

                return true;
            });
        $handler->expects(self::once())
            ->method('handle')
            ->willReturnCallback(static function () use (&$events): void {
                $events[] = 'handle';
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

        self::assertSame(['clear', 'supports', 'handle'], $events);
    }

    public function testOrdinaryTextDoesNotClearActiveFlow(): void
    {
        $context = new TelegramUserContext(new User(123456), 'en', 123456, 111);
        $contextResolver = $this->createMock(TelegramUserContextResolver::class);
        $contextResolver->method('resolve')->willReturn($context);

        $stateRepository = $this->createMock(UserInteractionStateRepository::class);
        $stateRepository->expects(self::never())->method('clear');

        $handler = $this->createMock(UserContextFlowHandlerInterface::class);
        $handler->expects(self::once())->method('supports')->willReturn(true);
        $handler->expects(self::once())->method('handle');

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

    public function testInterceptingFamilyHandlerCanConsumeTextAfterSupportsLookup(): void
    {
        $family = Family::create(
            'Smith Family',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('USD'),
            CurrencyCode::fromString('USD'),
        );
        $context = new TelegramFamilyMemberContext(
            new TelegramUserContext(new User(123456), 'en', 123456, 111),
            $family,
        );
        $contextResolver = $this->createMock(TelegramUserContextResolver::class);
        $contextResolver->method('resolve')->willReturn($context);
        $stateRepository = $this->createMock(UserInteractionStateRepository::class);
        $stateRepository->expects(self::never())->method('clear');

        $handler = $this->createMock(InterceptingFamilyContextFlowHandlerInterface::class);
        $handler->expects(self::once())->method('supports')->willReturn(false);
        $handler->expects(self::once())->method('tryHandle')->willReturn(true);
        $handler->expects(self::never())->method('handle');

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
            [$handler],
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

    public function testInterceptingFamilyHandlerUsesRegularRouteWhenSupported(): void
    {
        $family = Family::create(
            'Smith Family',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('USD'),
            CurrencyCode::fromString('USD'),
        );
        $context = new TelegramFamilyMemberContext(
            new TelegramUserContext(new User(123456), 'en', 123456, 111),
            $family,
        );
        $contextResolver = $this->createMock(TelegramUserContextResolver::class);
        $contextResolver->method('resolve')->willReturn($context);
        $stateRepository = $this->createMock(UserInteractionStateRepository::class);
        $stateRepository->expects(self::never())->method('clear');

        $handler = $this->createMock(InterceptingFamilyContextFlowHandlerInterface::class);
        $handler->expects(self::once())->method('supports')->willReturn(true);
        $handler->expects(self::never())->method('tryHandle');
        $handler->expects(self::once())->method('handle');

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
            [$handler],
        );

        $router->route(TelegramUpdate::fromArray([
            'update_id' => 5,
            'message' => [
                'message_id' => 14,
                'chat' => ['id' => 111],
                'text' => '/history',
            ],
        ]));
    }

    public function testFamilyHandlerIsSkippedBeforeSupportsWhenContextHasNoFamily(): void
    {
        $context = new TelegramUserContext(new User(123456), 'en', 123456, 111);
        $contextResolver = $this->createMock(TelegramUserContextResolver::class);
        $contextResolver->method('resolve')->willReturn($context);

        $stateRepository = $this->createMock(UserInteractionStateRepository::class);
        $stateRepository->expects(self::never())->method('clear');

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
