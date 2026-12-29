<?php

declare(strict_types=1);

namespace App\Presentation\Telegram\Context;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Family\Application\Query\FamilySettingsView;
use App\Family\Application\Query\GetUserFamiliesQuery;
use App\Identity\Application\Command\SwitchActiveFamilyCommand;
use App\Presentation\Telegram\TelegramUpdateIdempotencyKey;
use App\Identity\Domain\Entity\User;

readonly class ResolveActiveFamilyForUser
{
    public function __construct(private MessageBusDispatcherInterface $messageBusDispatcher) {}

    public function __invoke(User $user, int $updateId): ?FamilySettingsView
    {
        $activeFamilyId = $user->getActiveFamilyId();
        if ($activeFamilyId === null) {
            return null;
        }

        /** @var FamilySettingsView[] $families */
        $families = $this->messageBusDispatcher->dispatchQuery(new GetUserFamiliesQuery($user->getId()));
        foreach ($families as $family) {
            if ($family->familyId->equals($activeFamilyId)) {
                return $family;
            }
        }

        $this->messageBusDispatcher->dispatchCommand(new SwitchActiveFamilyCommand(
            userId: $user->getId(),
            activeFamilyId: null,
            idempotencyKey: TelegramUpdateIdempotencyKey::forUpdate($updateId, 'identity.active_family.clear'),
        ));

        return null;
    }
}
