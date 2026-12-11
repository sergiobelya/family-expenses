<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Family\Application\Command\JoinFamilyByInvitationCommand;
use App\Family\Application\Command\JoinFamilyByInvitationResult;
use App\Family\Application\Query\GetJoinInvitationPreviewQuery;
use App\Family\Application\Query\JoinInvitationPreview;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\JoinFamilyFlowHandler;
use App\Presentation\Telegram\Keyboard\MainMenuKeyboard;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class JoinFamilyFlowHandlerTest extends TestCase
{
    public function testInvitationPreviewAndConfirmationUseApplicationUseCases(): void
    {
        $family = Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $user = new User(123456);
        $context = new TelegramUserContext($user, 'en', 123456, 111);
        $token = 'invite-token';
        $preview = new JoinInvitationPreview($family->getId(), (string) $family->getName(), false);
        $joinResult = new JoinFamilyByInvitationResult($family->getId(), (string) $family->getName(), false);
        $messages = [];

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $key): string => $key);
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects(self::once())->method('answerCallbackQuery')->with('join-confirm');
        $telegramClient->method('sendMessage')->willReturnCallback(
            static function ($chatId, $text, $replyMarkup) use (&$messages): array {
                $messages[] = ['chat_id' => $chatId, 'text' => $text, 'reply_markup' => $replyMarkup];

                return [];
            },
        );

        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())
            ->method('dispatchQuery')
            ->with(self::callback(
                static fn(GetJoinInvitationPreviewQuery $query): bool => $query->token === $token
                    && $query->userId->equals($user->getId()),
            ))
            ->willReturn($preview);
        $messageBus->expects(self::once())
            ->method('dispatchCommand')
            ->with(self::callback(
                static fn(JoinFamilyByInvitationCommand $command): bool => $command->token === $token
                    && $command->userId->equals($user->getId()),
            ))
            ->willReturn($joinResult);

        $handler = new JoinFamilyFlowHandler(
            $telegramClient,
            $messageBus,
            new MainMenuKeyboard($translator),
            $translator,
        );

        $handler->handle($this->startInviteUpdate($token), $context);
        $callbackData = $messages[0]['reply_markup']['inline_keyboard'][0][0]['callback_data'];
        self::assertSame(CallbackActions::FAMILY_JOIN_CONFIRM_PREFIX . $token, $callbackData);

        $handler->handle($this->confirmUpdate($callbackData), $context);

        self::assertCount(2, $messages);
        self::assertSame('family.join.confirm_title', $messages[0]['text']);
        self::assertSame('family.join.joined_success', $messages[1]['text']);
        self::assertSame(111, $messages[1]['chat_id']);
    }

    public function testUnavailableInvitationShowsInvalidMessage(): void
    {
        $user = new User(123456);
        $context = new TelegramUserContext($user, 'en', 123456, 111);
        $messages = [];

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $key): string => $key);
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects(self::once())->method('sendMessage')->willReturnCallback(
            static function ($chatId, $text) use (&$messages): array {
                $messages[] = ['chat_id' => $chatId, 'text' => $text];

                return [];
            },
        );
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())->method('dispatchQuery')->willReturn(null);
        $messageBus->expects(self::never())->method('dispatchCommand');

        $handler = new JoinFamilyFlowHandler(
            $telegramClient,
            $messageBus,
            new MainMenuKeyboard($translator),
            $translator,
        );

        $handler->handle($this->startInviteUpdate('missing'), $context);

        self::assertSame([['chat_id' => 111, 'text' => 'family.join.invalid_or_expired']], $messages);
    }

    private function startInviteUpdate(string $token): TelegramUpdate
    {
        return TelegramUpdate::fromArray([
            'update_id' => 1,
            'message' => [
                'message_id' => 10,
                'chat' => ['id' => 111],
                'from' => ['id' => 123456],
                'text' => '/start invite_' . $token,
            ],
        ]);
    }

    private function confirmUpdate(string $callbackData): TelegramUpdate
    {
        return TelegramUpdate::fromArray([
            'update_id' => 2,
            'callback_query' => [
                'id' => 'join-confirm',
                'from' => ['id' => 123456],
                'data' => $callbackData,
                'message' => [
                    'message_id' => 11,
                    'chat' => ['id' => 111],
                ],
            ],
        ]);
    }
}
