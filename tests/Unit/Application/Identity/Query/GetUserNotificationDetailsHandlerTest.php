<?php

namespace App\Tests\Unit\Application\Identity\Query;

use App\Core\Domain\ValueObject\UserId;
use App\Identity\Application\Query\GetUserNotificationDetailsHandler;
use App\Identity\Application\Query\GetUserNotificationDetailsQuery;
use App\Identity\Application\Query\UserNotificationDetails;
use App\Identity\Domain\Entity\User;
use App\Identity\Domain\Repository\UserRepositoryInterface;
use PHPUnit\Framework\TestCase;

final class GetUserNotificationDetailsHandlerTest extends TestCase
{
    public function testReturnsTelegramAddressAndCurrentLanguageForUser(): void
    {
        $userId = UserId::generate();
        $user = new User(123456, 'uk', $userId, displayName: 'Ada Lovelace');
        $repository = $this->createMock(UserRepositoryInterface::class);
        $repository->expects(self::once())
            ->method('findById')
            ->with($userId)
            ->willReturn($user);

        $result = (new GetUserNotificationDetailsHandler($repository))(
            new GetUserNotificationDetailsQuery($userId),
        );

        self::assertEquals(new UserNotificationDetails(123456, 'uk', 'Ada Lovelace'), $result);
    }

    public function testReturnsNullWhenUserNoLongerExists(): void
    {
        $userId = UserId::generate();
        $repository = $this->createMock(UserRepositoryInterface::class);
        $repository->expects(self::once())->method('findById')->with($userId)->willReturn(null);

        self::assertNull((new GetUserNotificationDetailsHandler($repository))(
            new GetUserNotificationDetailsQuery($userId),
        ));
    }
}
