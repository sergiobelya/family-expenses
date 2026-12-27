<?php

namespace App\Tests\Unit\Presentation\Telegram\Notification;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\Message\AsyncCommandQueueInterface;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\CommandExecutionId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\FamilyMemberId;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Application\Query\GetActiveFamilyMemberUserIdsForNotificationQuery;
use App\Family\Domain\Event\MemberJoined;
use App\Presentation\Telegram\Notification\NotifyFamilyMemberJoinedMessage;
use App\Presentation\Telegram\Notification\NotifyFamilyMembersOnMemberJoined;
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
        $queue = $this->createMock(AsyncCommandQueueInterface::class);
        $queuedKeys = [];
        $queue->expects(self::exactly(4))
            ->method('enqueueInteractive')
            ->willReturnCallback(function (NotifyFamilyMemberJoinedMessage $message, string $idempotencyKey) use (
                &$queuedKeys,
                $familyId,
                $joinedUserId,
            ): CommandExecution {
                self::assertTrue($familyId->equals($message->familyId));
                self::assertNotSame((string) $joinedUserId, (string) $message->recipientUserId);
                self::assertSame((string) $joinedUserId, (string) $message->joinedUserId);
                self::assertSame($message->idempotencyKey(), $idempotencyKey);
                self::assertLessThanOrEqual(128, strlen($idempotencyKey));
                $queuedKeys[(string) $message->recipientUserId][] = $idempotencyKey;

                return $this->execution($message, $idempotencyKey);
            });

        $scheduler = new NotifyFamilyMembersOnMemberJoined($dispatcher, $queue);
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
        $queue = $this->createMock(AsyncCommandQueueInterface::class);
        $queue->expects(self::never())->method('enqueueInteractive');

        (new NotifyFamilyMembersOnMemberJoined($dispatcher, $queue))($event);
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
        $queue = $this->createMock(AsyncCommandQueueInterface::class);
        $queue->expects(self::never())->method('enqueueInteractive');

        (new NotifyFamilyMembersOnMemberJoined($dispatcher, $queue))($event);
    }

    private function execution(NotifyFamilyMemberJoinedMessage $message, string $idempotencyKey): CommandExecution
    {
        return new CommandExecution(
            CommandExecutionId::generate(),
            $idempotencyKey,
            $message->getCommandType(),
            $message->toPayload(),
            CommandExecutionStatus::PENDING,
            null,
            new DateTimeImmutable('2026-12-27T00:00:00+00:00'),
            null,
            null,
        );
    }
}
