<?php

namespace App\Family\Domain\Event;

use App\Core\Domain\Event\AuditableEventInterface;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use DateTimeImmutable;
use DateTimeZone;

final readonly class FamilySettingsUpdated implements AuditableEventInterface
{
    private DateTimeImmutable $occurredAt;

    /**
     * @param array<string, mixed> $beforeData
     * @param array<string, mixed> $afterData
     */
    public function __construct(
        public FamilyId $familyId,
        public array $beforeData,
        public array $afterData,
        public ?UserId $actorUserId = null,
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
    public function getFamilyId(): FamilyId
    {
        return $this->familyId;
    }

    #[\Override]
    public function getActorUserId(): ?UserId
    {
        return $this->actorUserId;
    }

    #[\Override]
    public function getEntityType(): string
    {
        return 'family';
    }

    #[\Override]
    public function getEntityId(): string
    {
        return (string) $this->familyId;
    }

    #[\Override]
    public function getAction(): string
    {
        return 'family.settings_updated';
    }

    #[\Override]
    public function getBeforeData(): array
    {
        return $this->beforeData;
    }

    #[\Override]
    public function getAfterData(): array
    {
        return $this->afterData;
    }

}
