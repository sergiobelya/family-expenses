<?php

namespace App\Tests\Unit\Application\Identity\Event;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\FamilyMemberId;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Domain\Event\MemberJoined;
use App\Identity\Application\Command\SwitchActiveFamilyCommand;
use App\Identity\Application\Event\SwitchActiveFamilyOnMemberJoinedHandler;
use App\Identity\Domain\Entity\User;
use App\Identity\Domain\Repository\UserRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

class SwitchActiveFamilyOnMemberJoinedHandlerTest extends TestCase
{
    public function testDispatchesActiveFamilyCommandForJoinedUser(): void
    {
        $userId = new UserId(Uuid::v7());
        $familyId = new FamilyId(Uuid::v7());
        $memberId = new FamilyMemberId(Uuid::v7());

        $userRepository = $this->createMock(UserRepositoryInterface::class);
        $userRepository->expects(self::once())
            ->method('findById')
            ->with($userId)
            ->willReturn(new User(telegramUserId: 123456));
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects($this->once())
            ->method('dispatchCommand')
            ->with(self::callback(static function (object $command) use ($userId, $familyId): bool {
                return $command instanceof SwitchActiveFamilyCommand
                    && $command->userId === $userId
                    && $command->activeFamilyId === $familyId;
            }));

        $handler = new SwitchActiveFamilyOnMemberJoinedHandler($userRepository, $dispatcher);

        $event = new MemberJoined(
            memberId: $memberId,
            familyId: $familyId,
            userId: $userId,
        );
        $handler($event);
    }

    public function testDoesNotDispatchWhenUserNoLongerExists(): void
    {
        $userId = new UserId(Uuid::v7());
        $familyId = new FamilyId(Uuid::v7());

        $userRepository = $this->createMock(UserRepositoryInterface::class);
        $userRepository->expects(self::once())
            ->method('findById')
            ->with($userId)
            ->willReturn(null);
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::never())->method('dispatchCommand');

        $handler = new SwitchActiveFamilyOnMemberJoinedHandler($userRepository, $dispatcher);
        $handler(new MemberJoined(
            memberId: new FamilyMemberId(Uuid::v7()),
            familyId: $familyId,
            userId: $userId,
        ));
    }
}
