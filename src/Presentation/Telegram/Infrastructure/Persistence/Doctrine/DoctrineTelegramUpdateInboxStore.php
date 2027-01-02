<?php

namespace App\Presentation\Telegram\Infrastructure\Persistence\Doctrine;

use App\Presentation\Telegram\Inbox\TelegramUpdateInboxClaim;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxClaimResult;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxClaimStatus;
use App\Presentation\Telegram\Inbox\TelegramUpdateFailureClass;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxFailureResult;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxReplayClaim;
use App\Presentation\Telegram\Inbox\TelegramQuarantinedUpdate;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxStoreInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineTelegramUpdateInboxStore implements TelegramUpdateInboxStoreInterface
{
    public function __construct(
        private Connection $connection,
        private int $leaseSeconds,
        private int $replayPayloadRetentionDays = 7,
    ) {
        if ($this->leaseSeconds < 1 || $this->replayPayloadRetentionDays < 1) {
            throw new InvalidArgumentException('Telegram update inbox lease and payload retention must be positive.');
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

            $terminalState = $this->connection->fetchAssociative(
                'SELECT processed_at, quarantined_at FROM telegram_update_inbox WHERE update_id = :update_id',
                ['update_id' => $updateId],
            );
            if ($terminalState === false) {
                throw new LogicException('A Telegram update claim could not be found after a failed claim attempt.');
            }

            if ($terminalState['quarantined_at'] !== null) {
                return TelegramUpdateInboxClaimResult::quarantined();
            }

            return $terminalState['processed_at'] !== null
                ? TelegramUpdateInboxClaimResult::processed()
                : TelegramUpdateInboxClaimResult::inProgress();
        } finally {
            if (!$keepLock && $this->connection->isConnected()) {
                $this->releaseUpdateLock($updateId);
            }
        }
    }

    #[\Override]
    /** @param array<string, mixed>|null $replayPayload */
    public function recordFailure(
        TelegramUpdateInboxClaim $claim,
        TelegramUpdateFailureClass $failureClass,
        int $maxAttempts,
        ?array $replayPayload = null,
    ): TelegramUpdateInboxFailureResult {
        if ($maxAttempts < 1) {
            throw new InvalidArgumentException('Telegram update failure attempt limit must be positive.');
        }

        $encodedPayload = $replayPayload === null ? null : json_encode($replayPayload, JSON_THROW_ON_ERROR);
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
UPDATE telegram_update_inbox
SET failure_attempt_count = failure_attempt_count + 1,
    failure_class = :failure_class,
    sanitized_error = :sanitized_error,
    first_failure_at = COALESCE(first_failure_at, clock_timestamp()),
    last_failure_at = clock_timestamp(),
    quarantined_at = CASE
        WHEN failure_attempt_count + 1 >= :max_attempts OR replay_payload IS NOT NULL THEN clock_timestamp()
        ELSE NULL
    END,
    replay_payload = CASE
        WHEN failure_attempt_count + 1 >= :max_attempts THEN CASE
            WHEN replay_payload IS NOT NULL OR quarantined_at IS NULL THEN CAST(:replay_payload AS JSONB)
            ELSE NULL
        END
        ELSE replay_payload
    END,
    replay_payload_expires_at = CASE
        WHEN failure_attempt_count + 1 >= :max_attempts THEN CASE
            WHEN replay_payload IS NOT NULL THEN replay_payload_expires_at
            WHEN quarantined_at IS NULL AND CAST(:replay_payload AS JSONB) IS NOT NULL
                THEN clock_timestamp() + make_interval(days => :payload_retention_days)
            ELSE NULL
        END
        ELSE replay_payload_expires_at
    END,
    claim_token = NULL,
    lease_expires_at = NULL
WHERE update_id = :update_id
  AND claim_token = :claim_token
  AND processed_at IS NULL
RETURNING failure_attempt_count, quarantined_at
SQL,
            [
                'failure_class' => $failureClass->value,
                'sanitized_error' => $failureClass->sanitizedError(),
                'max_attempts' => $maxAttempts,
                'replay_payload' => $encodedPayload,
                'payload_retention_days' => $this->replayPayloadRetentionDays,
                'update_id' => $claim->updateId,
                'claim_token' => $claim->claimToken,
            ],
        );

        if ($row === false) {
            throw new LogicException('A Telegram update failure could not be recorded for its current claim.');
        }

        return new TelegramUpdateInboxFailureResult(
            (int) $row['failure_attempt_count'],
            $row['quarantined_at'] !== null,
        );
    }

    #[\Override]
    public function markProcessed(TelegramUpdateInboxClaim $claim): bool
    {
        return $this->connection->executeStatement(
            <<<'SQL'
UPDATE telegram_update_inbox
SET processed_at = clock_timestamp(),
    quarantined_at = NULL,
    replay_payload = NULL,
    replay_payload_expires_at = NULL,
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
    public function findQuarantined(int $limit): array
    {
        if ($limit < 1 || $limit > 500) {
            throw new InvalidArgumentException('Quarantined Telegram update list limit must be between 1 and 500.');
        }

        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
SELECT update_id, failure_attempt_count, failure_class, sanitized_error,
       first_failure_at, last_failure_at, quarantined_at
FROM telegram_update_inbox
WHERE quarantined_at IS NOT NULL
ORDER BY quarantined_at DESC, update_id DESC
LIMIT :limit
SQL,
            ['limit' => $limit],
            ['limit' => ParameterType::INTEGER],
        );

        return array_map(
            fn(array $row): TelegramQuarantinedUpdate => new TelegramQuarantinedUpdate(
                (int) $row['update_id'],
                (int) $row['failure_attempt_count'],
                is_string($row['failure_class']) ? TelegramUpdateFailureClass::tryFrom($row['failure_class']) : null,
                is_string($row['sanitized_error']) ? $row['sanitized_error'] : null,
                $this->dateTime($row['first_failure_at']),
                $this->dateTime($row['last_failure_at']),
                $this->dateTime($row['quarantined_at'])
                    ?? throw new LogicException('A quarantined Telegram update must have a timestamp.'),
            ),
            $rows,
        );
    }

    #[\Override]
    public function claimQuarantinedForReplay(int $updateId): ?TelegramUpdateInboxReplayClaim
    {
        if ($updateId < 1) {
            throw new InvalidArgumentException('Telegram update ID must be positive.');
        }
        if (!$this->tryAcquireUpdateLock($updateId)) {
            return null;
        }

        $claimToken = Uuid::v4()->toRfc4122();
        $keepLock = false;
        try {
            $row = $this->connection->fetchAssociative(
                <<<'SQL'
WITH replayable AS (
    SELECT update_id, replay_payload
    FROM telegram_update_inbox
    WHERE update_id = :update_id
      AND quarantined_at IS NOT NULL
      AND replay_payload IS NOT NULL
      AND replay_payload_expires_at > clock_timestamp()
      AND jsonb_typeof(replay_payload) = 'object'
      AND (claim_token IS NULL OR lease_expires_at <= clock_timestamp())
    FOR UPDATE
)
UPDATE telegram_update_inbox AS inbox
SET claim_token = :claim_token,
    lease_expires_at = clock_timestamp() + make_interval(secs => :lease_seconds)
FROM replayable
WHERE inbox.update_id = replayable.update_id
RETURNING replayable.replay_payload
SQL,
                [
                    'update_id' => $updateId,
                    'claim_token' => $claimToken,
                    'lease_seconds' => $this->leaseSeconds,
                ],
            );
            if ($row === false) {
                return null;
            }

            $payload = json_decode((string) $row['replay_payload'], true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($payload)) {
                throw new LogicException('A Telegram replay payload must be a JSON object.');
            }

            $keepLock = true;

            return new TelegramUpdateInboxReplayClaim(new TelegramUpdateInboxClaim($updateId, $claimToken), $payload);
        } finally {
            if (!$keepLock && $this->connection->isConnected()) {
                $this->releaseUpdateLock($updateId);
            }
        }
    }

    #[\Override]
    public function discardQuarantinedPayload(int $updateId): bool
    {
        if ($updateId < 1) {
            throw new InvalidArgumentException('Telegram update ID must be positive.');
        }
        if (!$this->tryAcquireUpdateLock($updateId)) {
            return false;
        }

        try {
            return $this->connection->executeStatement(
                <<<'SQL'
UPDATE telegram_update_inbox
SET replay_payload = NULL,
    replay_payload_expires_at = NULL
WHERE update_id = :update_id
  AND quarantined_at IS NOT NULL
  AND replay_payload IS NOT NULL
  AND (claim_token IS NULL OR lease_expires_at <= clock_timestamp())
SQL,
                ['update_id' => $updateId],
            ) === 1;
        } finally {
            if ($this->connection->isConnected()) {
                $this->releaseUpdateLock($updateId);
            }
        }
    }

    #[\Override]
    public function release(TelegramUpdateInboxClaim $claim): void
    {
        $this->releaseUpdateLock($claim->updateId);
    }

    #[\Override]
    public function releaseForRetry(TelegramUpdateInboxClaim $claim): void
    {
        $this->connection->executeStatement(
            <<<'SQL'
UPDATE telegram_update_inbox
SET claim_token = NULL,
    lease_expires_at = NULL
WHERE update_id = :update_id
  AND claim_token = :claim_token
  AND processed_at IS NULL
SQL,
            ['update_id' => $claim->updateId, 'claim_token' => $claim->claimToken],
        );
        $this->releaseUpdateLock($claim->updateId);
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
  AND telegram_update_inbox.quarantined_at IS NULL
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

    private function dateTime(mixed $value): ?DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }

        return is_string($value) ? new DateTimeImmutable($value, new DateTimeZone('UTC')) : null;
    }

}
