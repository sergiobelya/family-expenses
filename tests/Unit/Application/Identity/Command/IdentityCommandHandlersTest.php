<?php

namespace App\Tests\Unit\Application\Identity\Command;

use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Domain\Repository\FamilyMembershipInterface;
use App\Identity\Application\Command\ChangeUserLanguageCommand;
use App\Identity\Application\Command\ChangeUserLanguageHandler;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Identity\Application\Command\EnsureUserExistsCommand;
use App\Identity\Application\Command\EnsureUserExistsHandler;
use App\Identity\Application\Command\SwitchActiveFamilyCommand;
use App\Identity\Application\Command\SwitchActiveFamilyHandler;
use App\Core\Domain\ValueObject\FamilyId;
use App\Identity\Domain\Entity\User;
use App\Identity\Domain\Enum\UserLanguage;
use App\Identity\Domain\Repository\UserRepositoryInterface;
use PHPUnit\Framework\TestCase;

class IdentityCommandHandlersTest extends TestCase
{
    public function testEnsureUserExistsCreatesNewUser(): void
    {
        $userRepo = $this->createMock(UserRepositoryInterface::class);
        $userRepo->expects($this->once())->method('findByTelegramUserId')->with(123456)->willReturn(null);
        $userRepo->expects($this->once())->method('save')->with($this->isInstanceOf(User::class));

        $handler = new EnsureUserExistsHandler($userRepo);
        $user = $handler(new EnsureUserExistsCommand(123456, 'uk'));

        $this->assertSame(123456, $user->getTelegramUserId());
        $this->assertSame('uk', $user->getLanguage());
    }

    public function testEnsureUserExistsReturnsExistingUser(): void
    {
        $existing = new User(123456, 'en');

        $userRepo = $this->createMock(UserRepositoryInterface::class);
        $userRepo->expects($this->once())->method('findByTelegramUserId')->with(123456)->willReturn($existing);
        $userRepo->expects($this->never())->method('save');

        $handler = new EnsureUserExistsHandler($userRepo);
        $user = $handler(new EnsureUserExistsCommand(123456, 'uk'));

        $this->assertSame($existing, $user);
        $this->assertSame('en', $user->getLanguage());
        $this->assertSame(UserLanguage::ENGLISH->value, $user->getLanguage());
    }

    public function testEnsureUserExistsUpdatesExistingDisplayName(): void
    {
        $existing = new User(123456, 'en');

        $userRepo = $this->createMock(UserRepositoryInterface::class);
        $userRepo->expects(self::once())->method('findByTelegramUserId')->with(123456)->willReturn($existing);
        $userRepo->expects(self::once())->method('save')->with($existing);

        $handler = new EnsureUserExistsHandler($userRepo);
        $user = $handler(new EnsureUserExistsCommand(123456, displayName: 'Ada Lovelace'));

        self::assertSame($existing, $user);
        self::assertSame('Ada Lovelace', $user->getDisplayName());
    }

    public function testChangeUserLanguage(): void
    {
        $user = new User(123456, 'en');

        $userRepo = $this->createMock(UserRepositoryInterface::class);
        $userRepo->expects($this->once())->method('findById')->with($user->getId())->willReturn($user);
        $userRepo->expects($this->once())->method('save')->with($user);

        $handler = new ChangeUserLanguageHandler($userRepo, $this->createMock(CommandExecutionStoreInterface::class));
        $handler(new ChangeUserLanguageCommand($user->getId(), 'pl'));

        $this->assertSame('pl', $user->getLanguage());
    }

    public function testSwitchActiveFamily(): void
    {
        $user = new User(123456, 'en');
        $newFamilyId = FamilyId::generate();

        $userRepo = $this->createMock(UserRepositoryInterface::class);
        $userRepo->expects($this->once())->method('findById')->with($user->getId())->willReturn($user);
        $userRepo->expects($this->once())->method('save')->with($user);
        $familyMembership = $this->createMock(FamilyMembershipInterface::class);
        $familyMembership->expects(self::once())
            ->method('isMember')
            ->with($newFamilyId, $user->getId())
            ->willReturn(true);

        $handler = new SwitchActiveFamilyHandler(
            $userRepo,
            $familyMembership,
            $this->createMock(CommandExecutionStoreInterface::class),
        );
        $handler(new SwitchActiveFamilyCommand($user->getId(), $newFamilyId));

        $activeFamilyId = $user->getActiveFamilyId();
        self::assertNotNull($activeFamilyId);
        $this->assertTrue($newFamilyId->equals($activeFamilyId));
    }

    public function testSwitchActiveFamilyRejectsUnauthorizedFamily(): void
    {
        $user = new User(123456, 'en');
        $familyId = FamilyId::generate();

        $userRepo = $this->createMock(UserRepositoryInterface::class);
        $userRepo->expects(self::once())->method('findById')->with($user->getId())->willReturn($user);
        $userRepo->expects(self::never())->method('save');
        $familyMembership = $this->createMock(FamilyMembershipInterface::class);
        $familyMembership->expects(self::once())
            ->method('isMember')
            ->with($familyId, $user->getId())
            ->willReturn(false);

        $handler = new SwitchActiveFamilyHandler(
            $userRepo,
            $familyMembership,
            $this->createMock(CommandExecutionStoreInterface::class),
        );

        $this->expectException(NotFamilyMemberException::class);
        $handler(new SwitchActiveFamilyCommand($user->getId(), $familyId));
    }

    public function testSwitchActiveFamilyCanClearSelection(): void
    {
        $oldFamilyId = FamilyId::generate();
        $user = new User(123456, 'en');
        $user->switchActiveFamily($oldFamilyId);

        $userRepo = $this->createMock(UserRepositoryInterface::class);
        $userRepo->expects(self::once())->method('findById')->with($user->getId())->willReturn($user);
        $userRepo->expects(self::once())->method('save')->with($user);
        $familyMembership = $this->createMock(FamilyMembershipInterface::class);
        $familyMembership->expects(self::never())->method('isMember');

        $handler = new SwitchActiveFamilyHandler(
            $userRepo,
            $familyMembership,
            $this->createMock(CommandExecutionStoreInterface::class),
        );
        $handler(new SwitchActiveFamilyCommand($user->getId(), null));

        self::assertNull($user->getActiveFamilyId());
    }
}
