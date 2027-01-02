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
    private int $failureAttemptCount = 0;
    // @phpstan-ignore property.unusedType (Doctrine hydrates the DBAL-written failure metadata.)
    private ?string $failureClass = null;
    // @phpstan-ignore property.unusedType (Doctrine hydrates the DBAL-written failure metadata.)
    private ?string $sanitizedError = null;
    // @phpstan-ignore property.unusedType (Doctrine hydrates the DBAL-written failure metadata.)
    private ?DateTimeImmutable $firstFailureAt = null;
    // @phpstan-ignore property.unusedType (Doctrine hydrates the DBAL-written failure metadata.)
    private ?DateTimeImmutable $lastFailureAt = null;
    private ?string $claimToken = null;
    private ?DateTimeImmutable $leaseExpiresAt = null;
    /** @var array<string, mixed>|null */
    // @phpstan-ignore property.unusedType (Replay payload type is required by the Doctrine mapping.)
    private ?array $replayPayload = null; // @phpstan-ignore property.onlyWritten (Replay payload access is restricted to the DBAL store.)
    // @phpstan-ignore property.unusedType (Replay payload expiry is required by the Doctrine mapping.)
    private ?DateTimeImmutable $replayPayloadExpiresAt = null; // @phpstan-ignore property.onlyWritten (Replay payload expiry is managed by the DBAL store.)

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

    public function getFailureAttemptCount(): int
    {
        return $this->failureAttemptCount;
    }

    public function getFailureClass(): ?string
    {
        return $this->failureClass;
    }

    public function getSanitizedError(): ?string
    {
        return $this->sanitizedError;
    }

    public function getFirstFailureAt(): ?DateTimeImmutable
    {
        return $this->firstFailureAt;
    }

    public function getLastFailureAt(): ?DateTimeImmutable
    {
        return $this->lastFailureAt;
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
