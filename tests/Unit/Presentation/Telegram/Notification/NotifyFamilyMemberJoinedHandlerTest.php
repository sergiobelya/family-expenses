<?php

namespace App\Tests\Unit\Presentation\Telegram\Notification;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Application\Query\GetActiveFamilyMemberUserIdsForNotificationQuery;
use App\Identity\Application\Query\GetUserNotificationDetailsQuery;
use App\Identity\Application\Query\UserNotificationDetails;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Notification\NotifyFamilyMemberJoinedHandler;
use App\Family\Application\Message\NotifyFamilyMemberJoinedMessage;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Contracts\Translation\TranslatorInterface;

final class NotifyFamilyMemberJoinedHandlerTest extends TestCase
{
    public function testSendsLocalizedPrivateNotificationAndCommitsSuccessfulOutcome(): void
    {
        $recipientUserId = UserId::generate();
        $joinedUserId = UserId::generate();
        $familyId = FamilyId::generate();
        $message = new NotifyFamilyMemberJoinedMessage($familyId, $joinedUserId, $recipientUserId, str_repeat('a', 64));
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::exactly(3))
            ->method('dispatchQuery')
            ->willReturnCallback(static function (object $query) use (
                $familyId,
                $joinedUserId,
                $recipientUserId,
            ): array|UserNotificationDetails {
                if ($query instanceof GetActiveFamilyMemberUserIdsForNotificationQuery) {
                    self::assertTrue($familyId->equals($query->familyId));

                    return [
                        UserId::fromString((string) $joinedUserId),
                        UserId::fromString((string) $recipientUserId),
                    ];
                }

                if ($query instanceof GetUserNotificationDetailsQuery && $query->userId->equals($joinedUserId)) {
                    return new UserNotificationDetails(0, 'en', 'Ada & <Lovelace>');
                }

                self::assertEquals(new GetUserNotificationDetailsQuery($recipientUserId), $query);

                return new UserNotificationDetails(123456, 'uk', 'Recipient Name');
            });
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->expects(self::once())
            ->method('trans')
            ->with(
                'family.members.joined_notification',
                ['%{display_name}' => 'Ada &amp; &lt;Lovelace&gt;'],
                null,
                'uk',
            )
            ->willReturn('👋 New member: <b>Ada &amp; &lt;Lovelace&gt;</b>.');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('sendMessage')
            ->with(123456, '👋 New member: <b>Ada &amp; &lt;Lovelace&gt;</b>.')
            ->willReturn(['ok' => true]);
        $handler = new NotifyFamilyMemberJoinedHandler($dispatcher, $telegram, $translator);

        $prepared = $handler->prepare($message->toPayload(), $message->idempotencyKey());

        self::assertSame(
            ['idempotency_key' => $message->idempotencyKey(), 'status' => 'sent'],
            $prepared,
        );
        self::assertSame(['status' => 'sent'], $handler->commit($prepared, $message->idempotencyKey()));
    }

    public function testUsesLocalizedFallbackWhenDisplayNameIsUnavailable(): void
    {
        $recipientUserId = UserId::generate();
        $joinedUserId = UserId::generate();
        $message = new NotifyFamilyMemberJoinedMessage(
            FamilyId::generate(),
            $joinedUserId,
            $recipientUserId,
            str_repeat('e', 64),
        );
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::exactly(3))
            ->method('dispatchQuery')
            ->willReturnCallback(static function (object $query) use ($joinedUserId, $recipientUserId): array|UserNotificationDetails {
                if ($query instanceof GetActiveFamilyMemberUserIdsForNotificationQuery) {
                    return [$joinedUserId, $recipientUserId];
                }
                if ($query instanceof GetUserNotificationDetailsQuery && $query->userId->equals($joinedUserId)) {
                    return new UserNotificationDetails(0, 'en');
                }

                self::assertEquals(new GetUserNotificationDetailsQuery($recipientUserId), $query);

                return new UserNotificationDetails(654321, 'pl', 'Recipient Name');
            });
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->expects(self::once())
            ->method('trans')
            ->with('family.members.joined_notification_unknown', [], null, 'pl')
            ->willReturn('👋 Dołączyła nowa osoba.');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('sendMessage')
            ->with(654321, '👋 Dołączyła nowa osoba.')
            ->willReturn(['ok' => true]);
        $handler = new NotifyFamilyMemberJoinedHandler($dispatcher, $telegram, $translator);

        $prepared = $handler->prepare($message->toPayload(), $message->idempotencyKey());

        self::assertSame('sent', $prepared['status']);
    }

    public function testDoesNotSendWhenRecipientIsNoLongerActive(): void
    {
        $recipientUserId = UserId::generate();
        $joinedUserId = UserId::generate();
        $familyId = FamilyId::generate();
        $message = new NotifyFamilyMemberJoinedMessage($familyId, $joinedUserId, $recipientUserId, str_repeat('b', 64));
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatchQuery')
            ->with(self::isInstanceOf(GetActiveFamilyMemberUserIdsForNotificationQuery::class))
            ->willReturn([$joinedUserId]);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::never())->method('sendMessage');
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->expects(self::never())->method('trans');
        $handler = new NotifyFamilyMemberJoinedHandler($dispatcher, $telegram, $translator);

        $prepared = $handler->prepare($message->toPayload(), $message->idempotencyKey());

        self::assertSame(
            ['idempotency_key' => $message->idempotencyKey(), 'status' => 'recipient_inactive'],
            $prepared,
        );
        self::assertSame(
            ['status' => 'recipient_inactive'],
            $handler->commit($prepared, $message->idempotencyKey()),
        );
    }

    public function testDoesNotSendWhenJoinedMemberIsNoLongerActive(): void
    {
        $joinedUserId = UserId::generate();
        $recipientUserId = UserId::generate();
        $message = new NotifyFamilyMemberJoinedMessage(FamilyId::generate(), $joinedUserId, $recipientUserId, str_repeat('d', 64));
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::once())->method('dispatchQuery')->willReturn([$recipientUserId]);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::never())->method('sendMessage');
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->expects(self::never())->method('trans');
        $handler = new NotifyFamilyMemberJoinedHandler($dispatcher, $telegram, $translator);

        $prepared = $handler->prepare($message->toPayload(), $message->idempotencyKey());

        self::assertSame('joining_member_inactive', $prepared['status']);
        self::assertSame(
            ['status' => 'joining_member_inactive'],
            $handler->commit($prepared, $message->idempotencyKey()),
        );
    }

    public function testFailedTelegramDeliveryThrowsForInteractiveRetry(): void
    {
        $recipientUserId = UserId::generate();
        $joinedUserId = UserId::generate();
        $familyId = FamilyId::generate();
        $message = new NotifyFamilyMemberJoinedMessage($familyId, $joinedUserId, $recipientUserId, str_repeat('c', 64));
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->method('dispatchQuery')->willReturnCallback(static function (object $query) use (
            $familyId,
            $joinedUserId,
            $recipientUserId,
        ): array|UserNotificationDetails {
            if ($query instanceof GetActiveFamilyMemberUserIdsForNotificationQuery) {
                self::assertTrue($familyId->equals($query->familyId));

                return [$joinedUserId, $recipientUserId];
            }

            if ($query instanceof GetUserNotificationDetailsQuery && $query->userId->equals($joinedUserId)) {
                return new UserNotificationDetails(0, 'en');
            }

            self::assertEquals(new GetUserNotificationDetailsQuery($recipientUserId), $query);

            return new UserNotificationDetails(123456, 'en');
        });
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturn('A new member joined your family.');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('sendMessage')->willReturn(['ok' => false]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Telegram family member joined notification delivery failed.');

        (new NotifyFamilyMemberJoinedHandler($dispatcher, $telegram, $translator))
            ->prepare($message->toPayload(), $message->idempotencyKey());
    }
}
