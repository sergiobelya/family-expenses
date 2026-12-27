<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyMemberId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Application\Command\DeactivateFamilyMemberCommand;
use App\Family\Application\Command\DeactivateFamilyMemberHandler;
use App\Family\Application\Command\DeactivateFamilyMemberResult;
use App\Family\Application\Query\FamilyMemberView;
use App\Family\Application\Query\FamilySettingsView;
use App\Family\Application\Query\GetFamilyMembersQuery;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Exception\CannotDeactivateLastFamilyMemberException;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\ExceptionMapper\FamilyExceptionMapper;
use App\Presentation\Telegram\Flow\FamilyMemberDeactivationFlowHandler;
use App\Presentation\Telegram\MapExceptionToTranslatableMessage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Contracts\Translation\TranslatorInterface;

final class FamilyMemberDeactivationFlowHandlerTest extends TestCase
{
    public function testRequestAsksForConfirmationForMemberInActiveFamily(): void
    {
        $family = Family::create('Test family', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $actor = new User(123456);
        $targetId = FamilyMemberId::generate();
        $targetUserId = UserId::generate();
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatchQuery')
            ->with(self::isInstanceOf(GetFamilyMembersQuery::class))
            ->willReturn([
                new FamilyMemberView($targetId, $targetUserId, new \DateTimeImmutable('2026-01-01T00:00:00+00:00')),
            ]);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->with('request-callback');
        $telegram->expects(self::once())->method('sendMessage')->willReturnCallback(
            static function (int|string $chatId, string $text, ?array $replyMarkup) use ($targetId, $targetUserId): array {
                self::assertStringContainsString('family.members.confirm_deactivate', $text);
                self::assertStringContainsString(substr($targetUserId->toRfc4122(), 0, 8), $text);
                self::assertNotNull($replyMarkup);
                self::assertSame(
                    CallbackActions::FAMILY_MEMBER_DEACTIVATE_CONFIRM_PREFIX . $targetId->toRfc4122(),
                    $replyMarkup['inline_keyboard'][0][0]['callback_data'],
                );

                return [];
            },
        );

        $handler = $this->handler($telegram, $dispatcher);
        $context = $this->context($actor, $family);
        $update = $this->makeCallback(CallbackActions::FAMILY_MEMBER_DEACTIVATE_PREFIX, $targetId);

        self::assertTrue($handler->supports($update, $context));
        $handler->handle($update, $context);
    }

    public function testConfirmDispatchesAuthorizedCommandAndReturnsSelfToFamilySelector(): void
    {
        $family = Family::create('Test family', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $actor = new User(123456);
        $memberId = FamilyMemberId::generate();
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::once())->method('dispatchCommand')->with(self::callback(
            static fn(DeactivateFamilyMemberCommand $command): bool => $command->familyId->equals($family->getId())
                && $command->memberId->equals($memberId)
                && $command->deactivatedByUserId->equals($actor->getId()),
        ))->willReturn(new DeactivateFamilyMemberResult($actor->getId()));
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->with('confirm-callback');
        $telegram->expects(self::once())->method('sendMessage')->willReturnCallback(
            static function (int|string $chatId, string $text, ?array $replyMarkup): array {
                self::assertStringContainsString('family.members.self_deactivated', $text);
                self::assertNotNull($replyMarkup);
                self::assertSame(CallbackActions::FAMILY_SELECTOR, $replyMarkup['inline_keyboard'][0][0]['callback_data']);

                return [];
            },
        );

        $handler = $this->handler($telegram, $dispatcher);
        $context = $this->context($actor, $family);
        $handler->handle($this->makeCallback(CallbackActions::FAMILY_MEMBER_DEACTIVATE_CONFIRM_PREFIX, $memberId), $context);
    }

    public function testCannotDeactivateLastMemberShowsMappedFailure(): void
    {
        $family = Family::create('Test family', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $actor = new User(123456);
        $memberId = FamilyMemberId::generate();
        $command = new DeactivateFamilyMemberCommand($family->getId(), $memberId, $actor->getId());
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatchCommand')
            ->willThrowException(new HandlerFailedException(
                new Envelope($command),
                [DeactivateFamilyMemberHandler::class => CannotDeactivateLastFamilyMemberException::create()],
            ));
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('answerCallbackQuery')->with('confirm-callback');
        $telegram->expects(self::once())->method('sendMessage')->willReturnCallback(
            static function (int|string $chatId, string $text, ?array $replyMarkup): array {
                self::assertStringContainsString('family.members.last_active', $text);
                self::assertNotNull($replyMarkup);
                self::assertSame(CallbackActions::FAMILY_MEMBERS, $replyMarkup['inline_keyboard'][0][0]['callback_data']);

                return [];
            },
        );

        $handler = $this->handler($telegram, $dispatcher);
        $context = $this->context($actor, $family);

        $handler->handle($this->makeCallback(CallbackActions::FAMILY_MEMBER_DEACTIVATE_CONFIRM_PREFIX, $memberId), $context);
    }

    private function handler(
        TelegramApiClientInterface $telegram,
        MessageBusDispatcherInterface $dispatcher,
    ): FamilyMemberDeactivationFlowHandler {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn(string $id, array $parameters = []): string => $id . ' ' . implode(' ', $parameters),
        );

        return new FamilyMemberDeactivationFlowHandler(
            $telegram,
            $dispatcher,
            new MapExceptionToTranslatableMessage([new FamilyExceptionMapper()]),
            $translator,
        );
    }

    private function context(User $user, Family $family): TelegramFamilyMemberContext
    {
        return new TelegramFamilyMemberContext(
            new TelegramUserContext($user, 'en', 123456, 111),
            FamilySettingsView::fromFamily($family),
        );
    }

    private function makeCallback(string $prefix, FamilyMemberId $memberId): TelegramUpdate
    {
        return TelegramUpdate::fromArray([
            'update_id' => 1,
            'callback_query' => [
                'id' => str_contains($prefix, 'confirm') ? 'confirm-callback' : 'request-callback',
                'data' => $prefix . $memberId->toRfc4122(),
            ],
        ]);
    }
}
