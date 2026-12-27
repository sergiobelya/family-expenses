<?php

namespace App\Presentation\Telegram\Infrastructure\Persistence\Doctrine;

use App\Presentation\Telegram\Inbox\TelegramPollingCheckpoint;
use App\Presentation\Telegram\Inbox\TelegramPollingMode;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use LogicException;
use Throwable;

final readonly class DoctrineTelegramPollingCheckpointState
{
    private const int CHECKPOINT_ID = 1;

    public function lockOrRecover(
        Connection $connection,
        ?DateTimeImmutable $now,
        ?int $quietPeriodSeconds,
    ): TelegramPollingCheckpoint {
        $row = $this->checkpointRow($connection);
        if ($row === null) {
            return $this->initializeRecovery($connection);
        }

        $checkpoint = $this->decodeCheckpoint($row);
        if ($checkpoint === null) {
            return $this->repairCheckpoint($connection, $row);
        }

        if ($this->quietPeriodElapsed($checkpoint, $now, $quietPeriodSeconds)) {
            return $this->enterRecovery($connection, $checkpoint);
        }

        return $checkpoint;
    }

    private function initializeRecovery(Connection $connection): TelegramPollingCheckpoint
    {
        $epoch = $this->nextEpoch($connection, 0);
        $inserted = $this->insertInitialCheckpoint($connection, $epoch);
        $row = $this->checkpointRow($connection);
        if ($row === null) {
            throw new LogicException('The Telegram polling checkpoint could not be initialized.');
        }

        $checkpoint = $this->decodeCheckpoint($row);
        if ($checkpoint === null) {
            throw new LogicException('The initialized Telegram polling checkpoint is invalid.');
        }

        return new TelegramPollingCheckpoint(
            $checkpoint->checkpointUpdateId,
            $checkpoint->checkpointReceiptSequence,
            $checkpoint->lastReceivedAt,
            $checkpoint->epoch,
            $checkpoint->mode,
            $inserted,
            null,
        );
    }

    private function insertInitialCheckpoint(Connection $connection, int $epoch): bool
    {
        return $connection->executeStatement(
            <<<'SQL'
INSERT INTO telegram_polling_checkpoint
    (id, checkpoint_update_id, checkpoint_receipt_sequence, last_received_at, epoch, mode)
VALUES (:id, NULL, 0, NULL, :epoch, :mode)
ON CONFLICT (id) DO NOTHING
SQL,
            ['id' => self::CHECKPOINT_ID, 'epoch' => $epoch, 'mode' => TelegramPollingMode::RECOVERING->value],
        ) === 1;
    }

    private function quietPeriodElapsed(
        TelegramPollingCheckpoint $checkpoint,
        ?DateTimeImmutable $now,
        ?int $quietPeriodSeconds,
    ): bool {
        return $now !== null
            && $quietPeriodSeconds !== null
            && $checkpoint->mode === TelegramPollingMode::NORMAL
            && $checkpoint->lastReceivedAt !== null
            && $now->getTimestamp() - $checkpoint->lastReceivedAt->getTimestamp() >= $quietPeriodSeconds;
    }

    public function lockValidForCleanup(Connection $connection): ?TelegramPollingCheckpoint
    {
        $row = $this->checkpointRow($connection);

        return $row === null ? null : $this->decodeCheckpoint($row);
    }

    public function assertQuietPeriod(int $quietPeriodSeconds): void
    {
        if ($quietPeriodSeconds < 1) {
            throw new InvalidArgumentException('Telegram polling quiet period must be positive.');
        }
    }

    public function formatDateTime(DateTimeImmutable $dateTime): string
    {
        return $dateTime->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function enterRecovery(Connection $connection, TelegramPollingCheckpoint $checkpoint): TelegramPollingCheckpoint
    {
        $epoch = $this->nextEpoch($connection, $checkpoint->epoch);
        $connection->executeStatement(
            <<<'SQL'
UPDATE telegram_polling_checkpoint
SET checkpoint_update_id = NULL, epoch = :epoch, mode = :mode
WHERE id = :id
SQL,
            [
                'epoch' => $epoch,
                'mode' => TelegramPollingMode::RECOVERING->value,
                'id' => self::CHECKPOINT_ID,
            ],
        );

        return new TelegramPollingCheckpoint(
            null,
            $checkpoint->checkpointReceiptSequence,
            $checkpoint->lastReceivedAt,
            $epoch,
            TelegramPollingMode::RECOVERING,
            true,
            $checkpoint->checkpointUpdateId,
        );
    }

    /** @param array<string, mixed> $row */
    private function repairCheckpoint(Connection $connection, array $row): TelegramPollingCheckpoint
    {
        $storedEpoch = $this->integer($row['epoch'] ?? null);
        $epoch = $this->nextEpoch($connection, max(0, $storedEpoch ?? 0));
        $lastReceivedAt = $this->dateTime($row['last_received_at'] ?? null);
        $previousUpdateId = $this->integer($row['checkpoint_update_id'] ?? null);

        $this->writeRecoveryState($connection, $epoch, $lastReceivedAt);

        return new TelegramPollingCheckpoint(
            null,
            0,
            $lastReceivedAt,
            $epoch,
            TelegramPollingMode::RECOVERING,
            true,
            $previousUpdateId,
        );
    }

    private function writeRecoveryState(
        Connection $connection,
        int $epoch,
        ?DateTimeImmutable $lastReceivedAt,
    ): void {
        $connection->executeStatement(
            <<<'SQL'
UPDATE telegram_polling_checkpoint
SET checkpoint_update_id = NULL,
    checkpoint_receipt_sequence = :checkpoint_receipt_sequence,
    last_received_at = :last_received_at,
    epoch = :epoch,
    mode = :mode
WHERE id = :id
SQL,
            [
                'checkpoint_receipt_sequence' => 0,
                'last_received_at' => $lastReceivedAt === null ? null : $this->formatDateTime($lastReceivedAt),
                'epoch' => $epoch,
                'mode' => TelegramPollingMode::RECOVERING->value,
                'id' => self::CHECKPOINT_ID,
            ],
        );

    }

    /** @return array<string, mixed>|null */
    private function checkpointRow(Connection $connection): ?array
    {
        $row = $connection->fetchAssociative(
            <<<'SQL'
SELECT checkpoint_update_id, checkpoint_receipt_sequence, last_received_at, epoch, mode
FROM telegram_polling_checkpoint
WHERE id = :id
FOR UPDATE
SQL,
            ['id' => self::CHECKPOINT_ID],
        );

        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $row */
    private function decodeCheckpoint(array $row): ?TelegramPollingCheckpoint
    {
        $epoch = $this->integer($row['epoch'] ?? null);
        $sequence = $this->integer($row['checkpoint_receipt_sequence'] ?? null);
        $mode = is_string($row['mode'] ?? null) ? TelegramPollingMode::tryFrom($row['mode']) : null;
        $updateId = ($row['checkpoint_update_id'] ?? null) === null
            ? null
            : $this->integer($row['checkpoint_update_id']);
        $lastReceivedAt = $this->dateTime($row['last_received_at'] ?? null);

        if ($epoch === null || $epoch < 1 || $sequence === null || $sequence < 0 || $mode === null) {
            return null;
        }
        if (
            $mode === TelegramPollingMode::NORMAL
            && ($updateId === null || $updateId < 1 || $updateId === PHP_INT_MAX || $sequence < 1 || $lastReceivedAt === null)
        ) {
            return null;
        }
        if ($mode === TelegramPollingMode::RECOVERING && $updateId !== null) {
            return null;
        }

        return new TelegramPollingCheckpoint($updateId, $sequence, $lastReceivedAt, $epoch, $mode);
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

    private function nextEpoch(Connection $connection, int $storedEpoch): int
    {
        $receiptEpoch = $this->integer($connection->fetchOne('SELECT COALESCE(MAX(epoch), 0) FROM telegram_update_delivery_receipts'));
        $epoch = max($storedEpoch, $receiptEpoch ?? 0);
        if ($epoch === PHP_INT_MAX) {
            throw new LogicException('The Telegram polling epoch cannot be incremented.');
        }

        return $epoch + 1;
    }

    private function dateTime(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }
    }
}
