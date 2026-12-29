<?php

namespace App\Tests\Unit\Family\Application\Event;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\FamilyMemberId;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Application\Command\QueueFamilyMemberJoinedNotificationCommand;
use App\Family\Application\Event\NotifyFamilyMembersOnMemberJoined;
use App\Family\Application\Message\NotifyFamilyMemberJoinedMessage;
use App\Family\Application\Query\GetActiveFamilyMemberUserIdsForNotificationQuery;
use App\Family\Domain\Event\MemberJoined;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class NotifyFamilyMembersOnMemberJoinedTest extends TestCase
{
    public function testQueuesOneStablePrivateNotificationPerOtherActiveMember(): void
    {
        $familyId = FamilyId::generate();
        $joinedUserId = UserId::generate();
        $firstRecipientId = UserId::generate();
        $secondRecipientId = UserId::generate();
        $joinedAt = new DateTimeImmutable('2026-12-27T00:00:00.123456+00:00');
        $event = new MemberJoined(FamilyMemberId::generate(), $familyId, $joinedUserId, occurredAt: $joinedAt);
        $members = [$joinedUserId, $firstRecipientId, $secondRecipientId];
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::exactly(2))
            ->method('dispatchQuery')
            ->with(self::callback(
                static fn(GetActiveFamilyMemberUserIdsForNotificationQuery $query): bool => $query->familyId->equals($familyId),
            ))
            ->willReturn($members);
        $queuedKeys = [];
        $dispatcher->expects(self::exactly(4))
            ->method('dispatchCommand')
            ->willReturnCallback(function (QueueFamilyMemberJoinedNotificationCommand $command) use (
                &$queuedKeys,
                $familyId,
                $joinedUserId,
            ): null {
                self::assertTrue($familyId->equals($command->familyId));
                self::assertNotSame((string) $joinedUserId, (string) $command->recipientUserId);
                self::assertSame((string) $joinedUserId, (string) $command->joinedUserId);
                $message = new NotifyFamilyMemberJoinedMessage(
                    $command->familyId,
                    $command->joinedUserId,
                    $command->recipientUserId,
                    $command->eventId,
                );
                $idempotencyKey = $message->idempotencyKey();
                self::assertLessThanOrEqual(128, strlen($idempotencyKey));
                $queuedKeys[(string) $command->recipientUserId][] = $idempotencyKey;

                return null;
            });

        $scheduler = new NotifyFamilyMembersOnMemberJoined($dispatcher);
        $scheduler($event);
        $scheduler($event);

        self::assertSame([
            $queuedKeys[(string) $firstRecipientId][0],
            $queuedKeys[(string) $secondRecipientId][0],
        ], [
            $queuedKeys[(string) $firstRecipientId][1],
            $queuedKeys[(string) $secondRecipientId][1],
        ]);
    }

    public function testDoesNotQueueNotificationWhenJoiningMemberIsTheOnlyMember(): void
    {
        $familyId = FamilyId::generate();
        $joinedUserId = UserId::generate();
        $event = new MemberJoined(FamilyMemberId::generate(), $familyId, $joinedUserId);
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatchQuery')
            ->with(self::callback(
                static fn(GetActiveFamilyMemberUserIdsForNotificationQuery $query): bool => $query->familyId->equals($familyId),
            ))
            ->willReturn([$joinedUserId]);
        $dispatcher->expects(self::never())->method('dispatchCommand');

        (new NotifyFamilyMembersOnMemberJoined($dispatcher))($event);
    }

    public function testDoesNotQueueNotificationIfJoiningMemberIsNoLongerActive(): void
    {
        $familyId = FamilyId::generate();
        $joinedUserId = UserId::generate();
        $event = new MemberJoined(FamilyMemberId::generate(), $familyId, $joinedUserId);
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatchQuery')
            ->willReturn([UserId::generate()]);
        $dispatcher->expects(self::never())->method('dispatchCommand');

        (new NotifyFamilyMembersOnMemberJoined($dispatcher))($event);
    }
}
