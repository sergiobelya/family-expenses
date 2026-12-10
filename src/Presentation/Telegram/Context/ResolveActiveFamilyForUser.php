<?php

declare(strict_types=1);

namespace App\Presentation\Telegram\Context;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Family\Application\Query\GetUserFamiliesQuery;
use App\Family\Domain\Entity\Family;
use App\Identity\Application\Command\SwitchActiveFamilyCommand;
use App\Identity\Domain\Entity\User;

readonly class ResolveActiveFamilyForUser
{
    public function __construct(private MessageBusDispatcherInterface $messageBusDispatcher) {}

    public function __invoke(User $user): ?Family
    {
        $activeFamilyId = $user->getActiveFamilyId();
        if ($activeFamilyId === null) {
            return null;
        }

        /** @var Family[] $families */
        $families = $this->messageBusDispatcher->dispatchQuery(new GetUserFamiliesQuery($user->getId()));
        foreach ($families as $family) {
            if ($family->getId()->equals($activeFamilyId)) {
                return $family;
            }
        }

        $this->messageBusDispatcher->dispatchCommand(new SwitchActiveFamilyCommand(
            userId: $user->getId(),
            activeFamilyId: null,
        ));

        return null;
    }
}
