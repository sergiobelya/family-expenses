<?php

namespace App\Presentation\Telegram\Notification;

use App\Core\Application\Message\InteractiveMessageInterface;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Domain\Event\MemberJoined;
use InvalidArgumentException;

final readonly class NotifyFamilyMemberJoinedMessage implements InteractiveMessageInterface
{
    public const string TYPE = 'family.member_joined.notify';

    public function __construct(
        public FamilyId $familyId,
        public UserId $joinedUserId,
        public UserId $recipientUserId,
        public string $eventId,
    ) {
        if (preg_match('/\A[a-f0-9]{64}\z/', $eventId) !== 1) {
            throw new InvalidArgumentException('Invalid family member joined event identifier.');
        }
    }

    public static function eventIdFor(MemberJoined $event): string
    {
        return hash('sha256', implode(':', [
            (string) $event->familyId,
            (string) $event->memberId,
            $event->getOccurredAt()->format('U.u'),
        ]));
    }

    public function idempotencyKey(): string
    {
        return self::TYPE . ':' . hash('sha256', implode(':', [
            (string) $this->familyId,
            $this->eventId,
            (string) $this->recipientUserId,
        ]));
    }

    #[\Override]
    public function getCommandType(): string
    {
        return self::TYPE;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function toPayload(): array
    {
        return [
            'family_id' => (string) $this->familyId,
            'joined_user_id' => (string) $this->joinedUserId,
            'recipient_user_id' => (string) $this->recipientUserId,
            'event_id' => $this->eventId,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromPayload(array $payload): self
    {
        $familyId = $payload['family_id'] ?? null;
        $joinedUserId = $payload['joined_user_id'] ?? null;
        $recipientUserId = $payload['recipient_user_id'] ?? null;
        $eventId = $payload['event_id'] ?? null;
        if (
            !is_string($familyId)
            || !is_string($joinedUserId)
            || !is_string($recipientUserId)
            || !is_string($eventId)
        ) {
            throw new InvalidArgumentException('Invalid family member joined notification payload.');
        }

        return new self(
            FamilyId::fromString($familyId),
            UserId::fromString($joinedUserId),
            UserId::fromString($recipientUserId),
            $eventId,
        );
    }
}
