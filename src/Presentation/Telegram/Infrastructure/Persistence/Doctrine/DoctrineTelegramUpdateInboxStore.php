<?php

namespace App\Presentation\Telegram\Infrastructure\Persistence\Doctrine;

use App\Presentation\Telegram\Inbox\TelegramUpdateInboxClaim;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxClaimResult;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxClaimStatus;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxEntry;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxStoreInterface;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineTelegramUpdateInboxStore implements TelegramUpdateInboxStoreInterface
{
    public function __construct(
        private Connection $connection,
        private int $leaseSeconds,
    ) {
        if ($this->leaseSeconds < 1) {
            throw new InvalidArgumentException('Telegram update inbox lease duration must be positive.');
        }
    }

    #[\Override]
    public function claim(int $updateId): TelegramUpdateInboxClaimResult
    {
        if (!$this->tryAcquireUpdateLock($updateId)) {
            return TelegramUpdateInboxClaimResult::inProgress();
        }

        $claimToken = Uuid::v4()->toRfc4122();
        $keepLock = false;
        try {
            $claim = $this->claimInDatabase($updateId, $claimToken);
            if ($claim !== null) {
                $keepLock = true;
                return TelegramUpdateInboxClaimResult::claimed($claim);
            }

            $processedAt = $this->connection->fetchOne(
                'SELECT processed_at FROM telegram_update_inbox WHERE update_id = :update_id',
                ['update_id' => $updateId],
            );
            if ($processedAt === false) {
                throw new LogicException('A Telegram update claim could not be found after a failed claim attempt.');
            }

            return $processedAt !== null
                ? TelegramUpdateInboxClaimResult::processed()
                : TelegramUpdateInboxClaimResult::inProgress();
        } finally {
            if (!$keepLock && $this->connection->isConnected()) {
                $this->releaseUpdateLock($updateId);
            }
        }
    }

    #[\Override]
    public function markProcessed(TelegramUpdateInboxClaim $claim): bool
    {
        return $this->connection->executeStatement(
            <<<'SQL'
UPDATE telegram_update_inbox
SET processed_at = clock_timestamp(),
    claim_token = NULL,
    lease_expires_at = NULL
WHERE update_id = :update_id
  AND claim_token = :claim_token
  AND processed_at IS NULL
SQL,
            ['update_id' => $claim->updateId, 'claim_token' => $claim->claimToken],
        ) === 1;
    }

    #[\Override]
    public function release(TelegramUpdateInboxClaim $claim): void
    {
        $this->releaseUpdateLock($claim->updateId);
    }

    #[\Override]
    public function getLatestReceivedUpdate(): ?TelegramUpdateInboxEntry
    {
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
SELECT update_id, received_at, processed_at
FROM telegram_update_inbox
ORDER BY received_at DESC, update_id DESC
LIMIT 1
SQL,
        );
        if ($row === false) {
            return null;
        }

        return new TelegramUpdateInboxEntry(
            (int) $row['update_id'],
            $this->dateTime((string) $row['received_at']),
            $row['processed_at'] === null ? null : $this->dateTime((string) $row['processed_at']),
        );
    }

    private function tryAcquireUpdateLock(int $updateId): bool
    {
        $result = $this->connection->fetchOne(
            "SELECT pg_try_advisory_lock(hashtextextended(:lock_key, 0))",
            ['lock_key' => 'telegram-update-inbox:' . $updateId],
        );

        return $result === true || $result === 1 || $result === '1' || $result === 't';
    }

    private function claimInDatabase(int $updateId, string $claimToken): ?TelegramUpdateInboxClaim
    {
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
INSERT INTO telegram_update_inbox (id, update_id, received_at, processed_at, claim_token, lease_expires_at)
VALUES (:id, :update_id, clock_timestamp(), NULL, :claim_token, clock_timestamp() + make_interval(secs => :lease_seconds))
ON CONFLICT (update_id) DO UPDATE
SET claim_token = EXCLUDED.claim_token,
    lease_expires_at = EXCLUDED.lease_expires_at
WHERE telegram_update_inbox.processed_at IS NULL
  AND (telegram_update_inbox.lease_expires_at IS NULL OR telegram_update_inbox.lease_expires_at <= clock_timestamp())
RETURNING update_id
SQL,
            [
                'id' => Uuid::v7()->toRfc4122(),
                'update_id' => $updateId,
                'claim_token' => $claimToken,
                'lease_seconds' => $this->leaseSeconds,
            ],
        );

        return $row === false ? null : new TelegramUpdateInboxClaim($updateId, $claimToken);
    }

    private function releaseUpdateLock(int $updateId): void
    {
        $this->connection->fetchOne(
            'SELECT pg_advisory_unlock(hashtextextended(:lock_key, 0))',
            ['lock_key' => 'telegram-update-inbox:' . $updateId],
        );
    }

    private function dateTime(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}
