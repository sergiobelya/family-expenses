<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyMemberId;
use App\Core\Domain\ValueObject\Timezone;
use App\Family\Application\Query\FamilyMemberView;
use App\Family\Application\Query\FamilySettingsView;
use App\Family\Application\Query\GetFamilyMembersQuery;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\FamilyMembersFlowHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class FamilyMembersFlowHandlerTest extends TestCase
{
    public function testListsEachFamilyMemberWithFamilyScopedDeactivationCallback(): void
    {
        $family = Family::create('Test family', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $user = new User(123456);
        $memberId = FamilyMemberId::generate();
        $member = new FamilyMemberView($memberId, $user->getId(), new \DateTimeImmutable('2026-01-01T00:00:00+00:00'));
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatchQuery')
            ->with(self::callback(
                static fn(GetFamilyMembersQuery $query): bool => $query->familyId->equals($family->getId())
                    && $query->requestedByUserId->equals($user->getId()),
            ))
            ->willReturn([$member]);

        $keyboard = null;
        $text = '';
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('sendMessage')->willReturnCallback(
            static function (int|string $chatId, string $message, ?array $replyMarkup) use (&$keyboard, &$text): array {
                $text = $message;
                $keyboard = $replyMarkup;

                return [];
            },
        );

        $handler = new FamilyMembersFlowHandler($telegram, $dispatcher, $this->translator());
        $context = new TelegramFamilyMemberContext(
            new TelegramUserContext($user, 'en', 123456, 111),
            FamilySettingsView::fromFamily($family),
        );
        $update = TelegramUpdate::fromArray([
            'update_id' => 1,
            'callback_query' => ['id' => 'members-callback', 'data' => CallbackActions::FAMILY_MEMBERS],
        ]);

        self::assertTrue($handler->supports($update, $context));
        $handler->handle($update, $context);

        self::assertStringContainsString('family.members.member_row', $text);
        self::assertIsArray($keyboard);
        self::assertSame(
            CallbackActions::FAMILY_MEMBER_DEACTIVATE_PREFIX . $memberId->toRfc4122(),
            $keyboard['inline_keyboard'][0][0]['callback_data'],
        );
    }

    private function translator(): TranslatorInterface
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $id): string => $id);

        return $translator;
    }
}
