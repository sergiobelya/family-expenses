<?php

namespace App\Presentation\Telegram\Infrastructure\Persistence\Doctrine\Entity;

use App\Core\Domain\ValueObject\TelegramUpdateInboxId;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Uid\Uuid;

final class TelegramUpdateInbox
{
    private TelegramUpdateInboxId $id;
    private int $updateId;
    private DateTimeImmutable $receivedAt;
    private ?DateTimeImmutable $processedAt = null;
    private ?DateTimeImmutable $quarantinedAt = null;
    private ?string $claimToken = null;
    private ?DateTimeImmutable $leaseExpiresAt = null;

    public function __construct(
        int $updateId,
        ?Uuid $id = null,
        ?DateTimeImmutable $now = null,
    ) {
        $this->id = $id === null ? TelegramUpdateInboxId::generate() : TelegramUpdateInboxId::fromString((string) $id);
        $this->updateId = $updateId;
        $this->receivedAt = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function getId(): TelegramUpdateInboxId
    {
        return $this->id;
    }

    public function getUpdateId(): int
    {
        return $this->updateId;
    }

    public function getReceivedAt(): DateTimeImmutable
    {
        return $this->receivedAt;
    }

    public function getProcessedAt(): ?DateTimeImmutable
    {
        return $this->processedAt;
    }

    public function getQuarantinedAt(): ?DateTimeImmutable
    {
        return $this->quarantinedAt;
    }

    public function getClaimToken(): ?string
    {
        return $this->claimToken;
    }

    public function getLeaseExpiresAt(): ?DateTimeImmutable
    {
        return $this->leaseExpiresAt;
    }

    public function markAsClaimed(string $claimToken, DateTimeImmutable $leaseExpiresAt): void
    {
        $this->claimToken = $claimToken;
        $this->leaseExpiresAt = $leaseExpiresAt;
    }

    public function markAsProcessed(?DateTimeImmutable $now = null): void
    {
        $this->processedAt = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->claimToken = null;
        $this->leaseExpiresAt = null;
    }

    public function markAsQuarantined(?DateTimeImmutable $now = null): void
    {
        $this->quarantinedAt = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->claimToken = null;
        $this->leaseExpiresAt = null;
    }
}
