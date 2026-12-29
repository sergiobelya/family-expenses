<?php

namespace App\Tests\Unit\Presentation\Telegram\Context;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Family\Application\Query\FamilySettingsView;
use App\Family\Domain\Entity\Family;
use App\Family\Application\Query\GetUserFamiliesQuery;
use App\Identity\Application\Command\SwitchActiveFamilyCommand;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\Context\ResolveActiveFamilyForUser;
use PHPUnit\Framework\TestCase;

class ResolveActiveFamilyForUserTest extends TestCase
{
    public function testReturnsNullWithoutQueryingWhenUserHasNoActiveFamily(): void
    {
        $user = new User(123456);
        $messageBusDispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBusDispatcher->expects(self::never())->method('dispatchQuery');
        $messageBusDispatcher->expects(self::never())->method('dispatchCommand');

        $resolve = new ResolveActiveFamilyForUser($messageBusDispatcher);

        self::assertNull($resolve($user, 123));
    }

    public function testReturnsActiveFamilyFromApplicationQuery(): void
    {
        $user = new User(123456);
        $family = $this->createFamily();
        $user->switchActiveFamily($family->getId());

        $messageBusDispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBusDispatcher->expects(self::once())
            ->method('dispatchQuery')
            ->with(self::callback(
                static fn(GetUserFamiliesQuery $query): bool => $query->userId->equals($user->getId()),
            ))
            ->willReturn([FamilySettingsView::fromFamily($family)]);
        $messageBusDispatcher->expects(self::never())->method('dispatchCommand');

        $resolve = new ResolveActiveFamilyForUser($messageBusDispatcher);

        self::assertEquals(FamilySettingsView::fromFamily($family), $resolve($user, 123));
    }

    public function testClearsStaleActiveFamilyThroughApplicationCommand(): void
    {
        $user = new User(123456);
        $familyId = $this->createFamily()->getId();
        $user->switchActiveFamily($familyId);

        $messageBusDispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBusDispatcher->expects(self::once())
            ->method('dispatchQuery')
            ->with(self::callback(
                static fn(GetUserFamiliesQuery $query): bool => $query->userId->equals($user->getId()),
            ))
            ->willReturn([]);
        $messageBusDispatcher->expects(self::once())
            ->method('dispatchCommand')
            ->with(self::callback(
                static fn(SwitchActiveFamilyCommand $command): bool => $command->userId->equals($user->getId())
                    && $command->activeFamilyId === null
                    && $command->idempotencyKey === 'telegram-update:123:identity.active_family.clear',
            ));

        $resolve = new ResolveActiveFamilyForUser($messageBusDispatcher);

        self::assertNull($resolve($user, 123));
    }

    private function createFamily(): Family
    {
        return Family::create(
            'Smiths',
            new Timezone('UTC'),
            new CurrencyCode('USD'),
            new CurrencyCode('USD'),
        );
    }
}
