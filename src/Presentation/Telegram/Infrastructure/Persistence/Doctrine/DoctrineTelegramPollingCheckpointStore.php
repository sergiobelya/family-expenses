<?php

namespace App\Presentation\Telegram\Infrastructure\Persistence\Doctrine;

use App\Presentation\Telegram\Inbox\TelegramPollingCheckpoint;
use App\Presentation\Telegram\Inbox\TelegramPollingCheckpointStoreInterface;
use App\Presentation\Telegram\Inbox\TelegramPollingMode;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxCleanupResult;
use App\Presentation\Telegram\Inbox\TelegramUpdateReceiptPrefix;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineTelegramPollingCheckpointStore implements TelegramPollingCheckpointStoreInterface
{
    public function __construct(
        private Connection $connection,
        private DoctrineTelegramPollingCheckpointState $checkpointState,
    ) {}

    #[\Override]
    public function getForPolling(DateTimeImmutable $now, int $quietPeriodSeconds): TelegramPollingCheckpoint
    {
        $this->checkpointState->assertQuietPeriod($quietPeriodSeconds);

        return $this->connection->transactional(
            fn(Connection $connection): TelegramPollingCheckpoint => $this->checkpointState->lockOrRecover($connection, $now, $quietPeriodSeconds),
        );
    }

    #[\Override]
    public function recordDelivery(
        int $updateId,
        DateTimeImmutable $receivedAt,
        int $quietPeriodSeconds,
    ): TelegramPollingCheckpoint {
        if ($updateId < 1) {
            throw new InvalidArgumentException('Telegram update ID must be positive.');
        }
        $this->checkpointState->assertQuietPeriod($quietPeriodSeconds);

        return $this->connection->transactional(fn(Connection $connection): TelegramPollingCheckpoint => $this->recordDeliveryInTransaction(
            $connection,
            $updateId,
            $receivedAt,
            $quietPeriodSeconds,
        ));
    }

    #[\Override]
    public function advance(): TelegramPollingCheckpoint
    {
        return $this->connection->transactional(
            fn(Connection $connection): TelegramPollingCheckpoint => $this->advanceInTransaction($connection),
        );
    }

    #[\Override]
    public function purgeCompletedBefore(
        DateTimeImmutable $completedBefore,
        DateTimeImmutable $quarantinedBefore,
    ): TelegramUpdateInboxCleanupResult {
        return $this->connection->transactional(
            fn(Connection $connection): TelegramUpdateInboxCleanupResult => $this->purgeInTransaction(
                $connection,
                $completedBefore,
                $quarantinedBefore,
            ),
        );
    }

    private function recordDeliveryInTransaction(
        Connection $connection,
        int $updateId,
        DateTimeImmutable $receivedAt,
        int $quietPeriodSeconds,
    ): TelegramPollingCheckpoint {
        $checkpoint = $this->checkpointState->lockOrRecover($connection, $receivedAt, $quietPeriodSeconds);
        $this->insertInboxRow($connection, $updateId, $receivedAt);
        $this->insertReceipt($connection, $checkpoint->epoch, $updateId, $receivedAt);
        $this->updateLastReceivedAt($connection, $receivedAt);

        return new TelegramPollingCheckpoint(
            $checkpoint->checkpointUpdateId,
            $checkpoint->checkpointReceiptSequence,
            $this->latestDate($checkpoint->lastReceivedAt, $receivedAt),
            $checkpoint->epoch,
            $checkpoint->mode,
            $checkpoint->recoveryStarted,
            $checkpoint->previousCheckpointUpdateId,
        );
    }

    private function insertReceipt(
        Connection $connection,
        int $epoch,
        int $updateId,
        DateTimeImmutable $receivedAt,
    ): void {
        $terminalAt = $connection->fetchOne(
            'SELECT COALESCE(processed_at, quarantined_at) FROM telegram_update_inbox WHERE update_id = :update_id',
            ['update_id' => $updateId],
        );
        if ($terminalAt === false) {
            throw new LogicException('A durable Telegram update receipt requires an inbox row.');
        }

        $connection->executeStatement(
            <<<'SQL'
INSERT INTO telegram_update_delivery_receipts (epoch, update_id, received_at)
VALUES (:epoch, :update_id, :received_at)
ON CONFLICT (epoch, update_id) DO NOTHING
SQL,
            [
                'epoch' => $epoch,
                'update_id' => $updateId,
                'received_at' => $this->checkpointState->formatDateTime($receivedAt),
            ],
        );
    }

    private function updateLastReceivedAt(Connection $connection, DateTimeImmutable $receivedAt): void
    {
        $formatted = $this->checkpointState->formatDateTime($receivedAt);
        $connection->executeStatement(
            <<<'SQL'
UPDATE telegram_polling_checkpoint
SET last_received_at = GREATEST(COALESCE(last_received_at, :received_at_first), :received_at_latest)
WHERE id = 1
SQL,
            ['received_at_first' => $formatted, 'received_at_latest' => $formatted],
        );
    }

    private function advanceInTransaction(Connection $connection): TelegramPollingCheckpoint
    {
        $checkpoint = $this->checkpointState->lockOrRecover($connection, null, null);
        $prefix = $this->findDonePrefix($connection, $checkpoint);
        if ($prefix->sequence === $checkpoint->checkpointReceiptSequence) {
            return $checkpoint;
        }

        $mode = $checkpoint->mode;
        if ($mode === TelegramPollingMode::RECOVERING && $prefix->containsCurrentEpoch) {
            $mode = TelegramPollingMode::NORMAL;
        }
        $nextUpdateId = $mode === TelegramPollingMode::NORMAL ? $prefix->updateId : null;
        $this->writeCheckpoint($connection, $prefix->sequence, $nextUpdateId, $mode);

        return new TelegramPollingCheckpoint(
            $nextUpdateId,
            $prefix->sequence,
            $checkpoint->lastReceivedAt,
            $checkpoint->epoch,
            $mode,
        );
    }

    private function findDonePrefix(
        Connection $connection,
        TelegramPollingCheckpoint $checkpoint,
    ): TelegramUpdateReceiptPrefix {
        $prefix = new TelegramUpdateReceiptPrefix(
            $checkpoint->checkpointReceiptSequence,
            $checkpoint->checkpointUpdateId,
            false,
        );
        $receipts = $connection->iterateAssociative(
            <<<'SQL'
SELECT r.receipt_sequence, r.epoch, r.update_id, i.processed_at, i.quarantined_at
FROM telegram_update_delivery_receipts AS r
INNER JOIN telegram_update_inbox AS i ON i.update_id = r.update_id
WHERE r.receipt_sequence > :checkpoint_receipt_sequence
ORDER BY r.receipt_sequence ASC
SQL,
            ['checkpoint_receipt_sequence' => $checkpoint->checkpointReceiptSequence],
        );

        foreach ($receipts as $receipt) {
            if ($receipt['processed_at'] === null && $receipt['quarantined_at'] === null) {
                break;
            }
            $prefix = $this->extendPrefix($prefix, $receipt, $checkpoint->epoch);
        }

        return $prefix;
    }

    /** @param array<string, mixed> $receipt */
    private function extendPrefix(
        TelegramUpdateReceiptPrefix $prefix,
        array $receipt,
        int $currentEpoch,
    ): TelegramUpdateReceiptPrefix {
        return new TelegramUpdateReceiptPrefix(
            $this->integer($receipt['receipt_sequence'])
                ?? throw new LogicException('A Telegram update receipt has an invalid sequence.'),
            $this->integer($receipt['update_id'])
                ?? throw new LogicException('A Telegram update receipt has an invalid update ID.'),
            $prefix->containsCurrentEpoch || $this->integer($receipt['epoch']) === $currentEpoch,
        );
    }

    private function writeCheckpoint(
        Connection $connection,
        int $receiptSequence,
        ?int $updateId,
        TelegramPollingMode $mode,
    ): void {
        $connection->executeStatement(
            <<<'SQL'
UPDATE telegram_polling_checkpoint
SET checkpoint_update_id = :checkpoint_update_id,
    checkpoint_receipt_sequence = :checkpoint_receipt_sequence,
    mode = :mode
WHERE id = 1
SQL,
            [
                'checkpoint_update_id' => $updateId,
                'checkpoint_receipt_sequence' => $receiptSequence,
                'mode' => $mode->value,
            ],
        );
    }

    private function purgeInTransaction(
        Connection $connection,
        DateTimeImmutable $completedBefore,
        DateTimeImmutable $quarantinedBefore,
    ): TelegramUpdateInboxCleanupResult {
        $replayPayloadsDeleted = $this->deleteExpiredReplayPayloads($connection);
        $checkpoint = $this->checkpointState->lockValidForCleanup($connection);
        if ($checkpoint === null) {
            return new TelegramUpdateInboxCleanupResult(0, 0, 0, $replayPayloadsDeleted);
        }
        $receiptsDeleted = $this->deleteCompletedReceipts(
            $connection,
            $checkpoint,
            $completedBefore,
            $quarantinedBefore,
        );
        $quarantinedRowsDeleted = $this->deleteOrphanedQuarantinedInboxRows(
            $connection,
            $quarantinedBefore,
        );
        $processedRowsDeleted = $this->deleteOrphanedProcessedInboxRows($connection, $completedBefore);

        return new TelegramUpdateInboxCleanupResult(
            $processedRowsDeleted + $quarantinedRowsDeleted,
            $receiptsDeleted,
            $quarantinedRowsDeleted,
            $replayPayloadsDeleted,
        );
    }

    private function deleteExpiredReplayPayloads(Connection $connection): int
    {
        return (int) $connection->executeStatement(
            <<<'SQL'
UPDATE telegram_update_inbox
SET replay_payload = NULL,
    replay_payload_expires_at = NULL
WHERE replay_payload_expires_at <= clock_timestamp()
SQL,
        );
    }

    private function deleteCompletedReceipts(
        Connection $connection,
        TelegramPollingCheckpoint $checkpoint,
        DateTimeImmutable $completedBefore,
        DateTimeImmutable $quarantinedBefore,
    ): int {
        return (int) $connection->executeStatement(
            <<<'SQL'
DELETE FROM telegram_update_delivery_receipts AS r
USING telegram_update_inbox AS i
WHERE i.update_id = r.update_id
  AND r.receipt_sequence <= :checkpoint_receipt_sequence
  AND (
      (i.processed_at IS NOT NULL AND i.processed_at < :completed_before)
      OR (i.quarantined_at IS NOT NULL AND i.quarantined_at < :quarantined_before)
  )
SQL,
            [
                'checkpoint_receipt_sequence' => $checkpoint->checkpointReceiptSequence,
                'completed_before' => $this->checkpointState->formatDateTime($completedBefore),
                'quarantined_before' => $this->checkpointState->formatDateTime($quarantinedBefore),
            ],
        );
    }

    private function deleteOrphanedProcessedInboxRows(Connection $connection, DateTimeImmutable $completedBefore): int
    {
        return (int) $connection->executeStatement(
            <<<'SQL'
DELETE FROM telegram_update_inbox AS i
WHERE i.processed_at IS NOT NULL
  AND i.processed_at < :completed_before
  AND NOT EXISTS (
      SELECT 1
      FROM telegram_update_delivery_receipts AS r
      WHERE r.update_id = i.update_id
  )
SQL,
            ['completed_before' => $this->checkpointState->formatDateTime($completedBefore)],
        );
    }

    private function deleteOrphanedQuarantinedInboxRows(
        Connection $connection,
        DateTimeImmutable $quarantinedBefore,
    ): int {
        return (int) $connection->executeStatement(
            <<<'SQL'
DELETE FROM telegram_update_inbox AS i
WHERE i.quarantined_at IS NOT NULL
  AND i.quarantined_at < :quarantined_before
  AND NOT EXISTS (
      SELECT 1
      FROM telegram_update_delivery_receipts AS r
      WHERE r.update_id = i.update_id
  )
SQL,
            ['quarantined_before' => $this->checkpointState->formatDateTime($quarantinedBefore)],
        );
    }

    private function insertInboxRow(Connection $connection, int $updateId, DateTimeImmutable $receivedAt): void
    {
        $connection->executeStatement(
            <<<'SQL'
INSERT INTO telegram_update_inbox (id, update_id, received_at, processed_at, claim_token, lease_expires_at)
VALUES (:id, :update_id, :received_at, NULL, NULL, NULL)
ON CONFLICT (update_id) DO NOTHING
SQL,
            [
                'id' => Uuid::v7()->toRfc4122(),
                'update_id' => $updateId,
                'received_at' => $this->checkpointState->formatDateTime($receivedAt),
            ],
        );
    }

    private function integer(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value) || preg_match('/^-?[0-9]+$/D', $value) !== 1) {
            return null;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT);

        return $parsed === false ? null : $parsed;
    }

    private function latestDate(?DateTimeImmutable $first, DateTimeImmutable $second): DateTimeImmutable
    {
        return $first !== null && $first > $second ? $first : $second;
    }
}
