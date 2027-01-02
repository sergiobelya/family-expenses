<?php

namespace App\Presentation\Telegram\Notification;

use App\Core\Application\Message\AsyncCommandHandlerInterface;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Application\Query\GetActiveFamilyMemberUserIdsForNotificationQuery;
use App\Family\Application\Message\NotifyFamilyMemberJoinedMessage;
use App\Identity\Application\Query\GetUserNotificationDetailsQuery;
use App\Identity\Application\Query\UserNotificationDetails;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class NotifyFamilyMemberJoinedHandler implements AsyncCommandHandlerInterface
{
    public function __construct(
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private TelegramApiClientInterface $telegramApiClient,
        private TranslatorInterface $translator,
    ) {}

    #[\Override]
    public function supports(string $commandType): bool
    {
        return $commandType === NotifyFamilyMemberJoinedMessage::TYPE;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    #[\Override]
    public function prepare(array $payload, string $idempotencyKey): array
    {
        $message = NotifyFamilyMemberJoinedMessage::fromPayload($payload);
        if ($message->idempotencyKey() !== $idempotencyKey) {
            throw new InvalidArgumentException('Family member joined notification idempotency key does not match.');
        }

        $activeUserIds = $this->messageBusDispatcher->dispatchQuery(
            new GetActiveFamilyMemberUserIdsForNotificationQuery($message->familyId),
        );
        if (!is_array($activeUserIds)) {
            throw new RuntimeException('Active family member query returned an invalid result.');
        }
        $activeUserIdsByValue = [];
        foreach ($activeUserIds as $activeUserId) {
            if (!$activeUserId instanceof UserId) {
                throw new RuntimeException('Active family member query returned an invalid user ID.');
            }
            $activeUserIdsByValue[(string) $activeUserId] = true;
        }

        if (!isset($activeUserIdsByValue[(string) $message->joinedUserId])) {
            return ['idempotency_key' => $idempotencyKey, 'status' => 'joining_member_inactive'];
        }
        if (!isset($activeUserIdsByValue[(string) $message->recipientUserId])) {
            return ['idempotency_key' => $idempotencyKey, 'status' => 'recipient_inactive'];
        }

        $recipient = $this->messageBusDispatcher->dispatchQuery(
            new GetUserNotificationDetailsQuery($message->recipientUserId),
        );
        if ($recipient === null) {
            return ['idempotency_key' => $idempotencyKey, 'status' => 'recipient_unavailable'];
        }
        if (!$recipient instanceof UserNotificationDetails) {
            throw new RuntimeException('User notification query returned an invalid result.');
        }

        $joinedMember = $this->messageBusDispatcher->dispatchQuery(
            new GetUserNotificationDetailsQuery($message->joinedUserId),
        );
        if ($joinedMember !== null && !$joinedMember instanceof UserNotificationDetails) {
            throw new RuntimeException('Joining user notification query returned an invalid result.');
        }

        $text = $this->notificationText($recipient, $joinedMember?->displayName);
        $response = $this->telegramApiClient->sendMessage($recipient->telegramUserId, $text);
        if (($response['ok'] ?? false) !== true) {
            throw new RuntimeException('Telegram family member joined notification delivery failed.');
        }

        return ['idempotency_key' => $idempotencyKey, 'status' => 'sent'];
    }

    private function notificationText(UserNotificationDetails $recipient, ?string $joinedDisplayName): string
    {
        if ($joinedDisplayName === null || trim($joinedDisplayName) === '') {
            return $this->translator->trans('family.members.joined_notification_unknown', [], null, $recipient->language);
        }

        return $this->translator->trans(
            'family.members.joined_notification',
            ['%{display_name}' => htmlspecialchars(trim($joinedDisplayName), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')],
            null,
            $recipient->language,
        );
    }

    /**
     * @param array<string, mixed> $preparedData
     * @return array<string, mixed>
     */
    #[\Override]
    public function commit(array $preparedData, string $idempotencyKey): array
    {
        $status = $preparedData['status'] ?? null;
        if (
            ($preparedData['idempotency_key'] ?? null) !== $idempotencyKey
            || !in_array($status, ['sent', 'recipient_unavailable', 'joining_member_inactive', 'recipient_inactive'], true)
        ) {
            throw new InvalidArgumentException('Invalid prepared family member joined notification.');
        }

        return ['status' => $status];
    }
}
