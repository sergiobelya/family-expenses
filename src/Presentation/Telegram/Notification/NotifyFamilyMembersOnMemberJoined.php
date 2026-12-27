<?php

namespace App\Presentation\Telegram\Notification;

use App\Core\Application\Message\AsyncCommandQueueInterface;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Application\Query\GetActiveFamilyMemberUserIdsForNotificationQuery;
use App\Family\Domain\Event\MemberJoined;
use RuntimeException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'event.transactional.bus')]
final readonly class NotifyFamilyMembersOnMemberJoined
{
    public function __construct(
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private AsyncCommandQueueInterface $commandQueue,
    ) {}

    public function __invoke(MemberJoined $event): void
    {
        $activeUserIds = $this->messageBusDispatcher->dispatchQuery(
            new GetActiveFamilyMemberUserIdsForNotificationQuery($event->familyId),
        );
        if (!is_array($activeUserIds)) {
            throw new RuntimeException('Active family member query returned an invalid result.');
        }

        $joiningUserIsActive = false;
        foreach ($activeUserIds as $activeUserId) {
            if (!$activeUserId instanceof UserId) {
                throw new RuntimeException('Active family member query returned an invalid user ID.');
            }
            if ((string) $activeUserId === (string) $event->userId) {
                $joiningUserIsActive = true;
                break;
            }
        }
        if (!$joiningUserIsActive) {
            return;
        }

        $eventId = NotifyFamilyMemberJoinedMessage::eventIdFor($event);
        foreach ($activeUserIds as $activeUserId) {
            if ((string) $activeUserId === (string) $event->userId) {
                continue;
            }

            $message = new NotifyFamilyMemberJoinedMessage(
                $event->familyId,
                $event->userId,
                $activeUserId,
                $eventId,
            );
            $this->commandQueue->enqueueInteractive($message, $message->idempotencyKey());
        }
    }
}
