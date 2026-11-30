<?php

namespace App\Identity\Domain\Event;

use App\Core\Domain\Event\AuditableEventInterface;
use App\Core\Domain\ValueObject\UserId;
use DateTimeImmutable;
use DateTimeZone;

final readonly class UserCreated implements AuditableEventInterface
{
    private DateTimeImmutable $occurredAt;

    public function __construct(
        public UserId $userId,
        public int $telegramUserId,
        public string $language,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        $this->occurredAt = $occurredAt ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    #[\Override]
    public function getOccurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    #[\Override]
    public function getFamilyId(): null
    {
        return null;
    }

    #[\Override]
    public function getActorUserId(): UserId
    {
        return $this->userId;
    }

    #[\Override]
    public function getEntityType(): string
    {
        return 'user';
    }

    #[\Override]
    public function getEntityId(): string
    {
        return (string) $this->userId;
    }

    #[\Override]
    public function getAction(): string
    {
        return 'user.created';
    }

    #[\Override]
    public function getBeforeData(): ?array
    {
        return null;
    }

    #[\Override]
    public function getAfterData(): array
    {
        return [
            'id' => (string) $this->userId,
            'telegram_user_id' => $this->telegramUserId,
            'language' => $this->language,
        ];
    }
}
