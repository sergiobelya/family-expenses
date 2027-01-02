<?php

declare(strict_types=1);

namespace App\Tests\Integration\Telegram;

use App\Presentation\Telegram\Inbox\TelegramPollingMode;
use App\Presentation\Telegram\Inbox\TelegramUpdateFailureClass;
use App\Presentation\Telegram\Infrastructure\Persistence\Doctrine\DoctrineTelegramPollingCheckpointState;
use App\Presentation\Telegram\Infrastructure\Persistence\Doctrine\DoctrineTelegramPollingCheckpointStore;
use App\Presentation\Telegram\Infrastructure\Persistence\Doctrine\DoctrineTelegramUpdateInboxStore;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;

final class TelegramPollingCheckpointStoreIntegrationTest extends PostgreSqlIntegrationTestCase
{
    private Connection $connection;

    private DoctrineTelegramPollingCheckpointStore $checkpointStore;

    private DoctrineTelegramUpdateInboxStore $inboxStore;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->database()->connection();
        $this->checkpointStore = new DoctrineTelegramPollingCheckpointStore(
            $this->connection,
            new DoctrineTelegramPollingCheckpointState(),
        );
        $this->inboxStore = new DoctrineTelegramUpdateInboxStore($this->connection, 300);
    }

    public function testFirstStartUsesOffsetlessRecoveryAndAdvancesAfterCompletion(): void
    {
        $now = $this->date('2026-12-01 10:00:00');

        $initial = $this->checkpointStore->getForPolling($now, 432_000);

        self::assertSame(TelegramPollingMode::RECOVERING, $initial->mode);
        self::assertTrue($initial->recoveryStarted);
        self::assertNull($initial->offset());

        $this->checkpointStore->recordDelivery(90_000, $now, 432_000);
        $this->checkpointStore->recordDelivery(90_000, $now, 432_000);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM telegram_update_delivery_receipts'));
        $this->completeInboxUpdate(90_000);
        $advanced = $this->checkpointStore->advance();

        self::assertSame(TelegramPollingMode::NORMAL, $advanced->mode);
        self::assertSame(90_000, $advanced->checkpointUpdateId);
        self::assertSame(1, $advanced->checkpointReceiptSequence);
        self::assertSame(90_001, $advanced->offset());
    }

    public function testQuietPeriodResetsOffsetAndAcceptsLowerIdentifier(): void
    {
        $lastReceivedAt = $this->date('2026-12-01 10:00:00');
        $this->completeDelivery(90_000, $lastReceivedAt);
        $this->connection->executeStatement(
            <<<'SQL'
INSERT INTO telegram_update_delivery_receipts (epoch, update_id, received_at)
VALUES (5, 90_000, :received_at)
SQL,
            ['received_at' => $lastReceivedAt->format('Y-m-d H:i:s')],
        );
        $now = $lastReceivedAt->modify('+5 days');
        $this->connection->executeStatement(
            'UPDATE telegram_polling_checkpoint SET last_received_at = :last_received_at WHERE id = 1',
            ['last_received_at' => $lastReceivedAt->format('Y-m-d H:i:s')],
        );

        $justBeforeThreshold = $this->checkpointStore->getForPolling($now->modify('-1 second'), 432_000);
        self::assertSame(TelegramPollingMode::NORMAL, $justBeforeThreshold->mode);
        self::assertSame(90_001, $justBeforeThreshold->offset());

        $recovery = $this->checkpointStore->getForPolling($now, 432_000);

        self::assertSame(TelegramPollingMode::RECOVERING, $recovery->mode);
        self::assertSame(6, $recovery->epoch);
        self::assertSame(90_000, $recovery->previousCheckpointUpdateId);
        self::assertNull($recovery->offset());

        $this->checkpointStore->recordDelivery(17, $now, 432_000);
        $this->completeInboxUpdate(17);
        $advanced = $this->checkpointStore->advance();

        self::assertSame(TelegramPollingMode::NORMAL, $advanced->mode);
        self::assertSame(17, $advanced->checkpointUpdateId);
        self::assertSame(18, $advanced->offset());
    }

    public function testCorruptCheckpointEntersRecoveryAndLogsPriorValueForCaller(): void
    {
        $this->completeDelivery(123, $this->date('2026-12-01 10:00:00'));
        $this->connection->executeStatement("UPDATE telegram_polling_checkpoint SET mode = 'invalid' WHERE id = 1");

        $checkpoint = $this->checkpointStore->getForPolling($this->date('2026-12-02 10:00:00'), 432_000);

        self::assertSame(TelegramPollingMode::RECOVERING, $checkpoint->mode);
        self::assertTrue($checkpoint->recoveryStarted);
        self::assertSame(123, $checkpoint->previousCheckpointUpdateId);
        self::assertSame(2, $checkpoint->epoch);
        self::assertNull($checkpoint->offset());
    }

    public function testCheckpointAtMaximumIntegerIsTreatedAsCorruptInsteadOfOverflowingOffset(): void
    {
        $now = $this->date('2026-12-01 10:00:00');
        $this->completeDelivery(17, $now);
        $this->connection->executeStatement(
            'UPDATE telegram_polling_checkpoint SET checkpoint_update_id = :update_id WHERE id = 1',
            ['update_id' => PHP_INT_MAX],
        );

        $checkpoint = $this->checkpointStore->getForPolling($now->modify('+1 second'), 432_000);

        self::assertSame(TelegramPollingMode::RECOVERING, $checkpoint->mode);
        self::assertTrue($checkpoint->recoveryStarted);
        self::assertSame(PHP_INT_MAX, $checkpoint->previousCheckpointUpdateId);
        self::assertNull($checkpoint->offset());
    }

    public function testCurrentEpochReceiptForCompletedEarlierUpdateClosesRecoveryWithoutRerouting(): void
    {
        $now = $this->date('2026-12-01 10:00:00');
        $this->completeDelivery(77, $now);
        $this->connection->executeStatement('DELETE FROM telegram_polling_checkpoint');

        $recovery = $this->checkpointStore->getForPolling($now->modify('+1 day'), 432_000);
        self::assertSame(TelegramPollingMode::RECOVERING, $recovery->mode);

        $this->checkpointStore->recordDelivery(77, $now->modify('+1 day'), 432_000);
        self::assertSame('PROCESSED', $this->inboxStore->claim(77)->status->name);
        $advanced = $this->checkpointStore->advance();

        self::assertSame(TelegramPollingMode::NORMAL, $advanced->mode);
        self::assertSame(77, $advanced->checkpointUpdateId);
        self::assertSame(2, $advanced->checkpointReceiptSequence);
    }

    public function testEarlierUnprocessedReceiptCompletesOnceBeforeRecoveryExits(): void
    {
        $now = $this->date('2026-12-01 10:00:00');
        $this->completeDelivery(17, $now);
        $this->checkpointStore->recordDelivery(90_000, $now, 432_000);
        self::assertSame(17, $this->checkpointStore->advance()->checkpointUpdateId);
        $this->connection->executeStatement('DELETE FROM telegram_polling_checkpoint');

        $recovery = $this->checkpointStore->getForPolling($now->modify('+1 day'), 432_000);
        self::assertSame(TelegramPollingMode::RECOVERING, $recovery->mode);
        $this->checkpointStore->recordDelivery(90_000, $now->modify('+1 day'), 432_000);
        $claim = $this->inboxStore->claim(90_000)->claim;
        self::assertNotNull($claim);
        self::assertTrue($this->inboxStore->markProcessed($claim));
        $this->inboxStore->release($claim);

        $advanced = $this->checkpointStore->advance();

        self::assertSame(TelegramPollingMode::NORMAL, $advanced->mode);
        self::assertSame(90_000, $advanced->checkpointUpdateId);
        self::assertSame(3, $advanced->checkpointReceiptSequence);
    }

    public function testCheckpointWaitsForContiguousReceiptPrefixNotNumericIds(): void
    {
        $now = $this->date('2026-12-01 10:00:00');
        $this->checkpointStore->getForPolling($now, 432_000);
        $this->checkpointStore->recordDelivery(17, $now, 432_000);
        $this->checkpointStore->recordDelivery(90_000, $now, 432_000);
        $firstClaim = $this->inboxStore->claim(17)->claim;
        $laterClaim = $this->inboxStore->claim(90_000)->claim;
        self::assertNotNull($firstClaim);
        self::assertNotNull($laterClaim);

        self::assertTrue($this->inboxStore->markProcessed($laterClaim));
        $this->inboxStore->release($laterClaim);
        $blocked = $this->checkpointStore->advance();
        self::assertSame(TelegramPollingMode::RECOVERING, $blocked->mode);
        self::assertSame(0, $blocked->checkpointReceiptSequence);
        self::assertNull($blocked->checkpointUpdateId);

        self::assertTrue($this->inboxStore->markProcessed($firstClaim));
        $this->inboxStore->release($firstClaim);
        $advanced = $this->checkpointStore->advance();

        self::assertSame(TelegramPollingMode::NORMAL, $advanced->mode);
        self::assertSame(90_000, $advanced->checkpointUpdateId);
        self::assertSame(2, $advanced->checkpointReceiptSequence);
    }

    public function testQuarantineCompletesItsReceiptForCheckpointAdvancement(): void
    {
        $now = $this->date('2026-12-01 10:00:00');
        $this->checkpointStore->getForPolling($now, 432_000);
        $this->checkpointStore->recordDelivery(22, $now, 432_000);
        $this->connection->executeStatement(
            'UPDATE telegram_update_inbox SET quarantined_at = :quarantined_at WHERE update_id = :update_id',
            ['quarantined_at' => $now->format('Y-m-d H:i:s'), 'update_id' => 22],
        );

        $checkpoint = $this->checkpointStore->advance();

        self::assertSame(TelegramPollingMode::NORMAL, $checkpoint->mode);
        self::assertSame(22, $checkpoint->checkpointUpdateId);
        self::assertSame(1, $checkpoint->checkpointReceiptSequence);
    }

    public function testReceiptWriteFailureRollsBackInboxAndCheckpointInitialization(): void
    {
        $this->connection->executeStatement(
            'ALTER TABLE telegram_update_delivery_receipts ADD CONSTRAINT chk_test_reject_receipt CHECK (false) NOT VALID',
        );
        try {
            try {
                $this->checkpointStore->recordDelivery(42, $this->date('2026-12-01 10:00:00'), 432_000);
                self::fail('The injected receipt constraint should fail the transaction.');
            } catch (\Throwable $exception) {
                self::assertStringContainsString('chk_test_reject_receipt', $exception->getMessage());
                self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM telegram_update_inbox'));
                self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM telegram_polling_checkpoint'));
                self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM telegram_update_delivery_receipts'));
            }
        } finally {
            $this->connection->executeStatement(
                'ALTER TABLE telegram_update_delivery_receipts DROP CONSTRAINT chk_test_reject_receipt',
            );
        }
    }

    public function testFailedQuietPeriodTransitionDoesNotChangeTheCheckpoint(): void
    {
        $lastReceivedAt = $this->date('2026-12-01 10:00:00');
        $this->completeDelivery(90_000, $lastReceivedAt);
        $this->connection->executeStatement(
            'ALTER TABLE telegram_polling_checkpoint ADD CONSTRAINT chk_test_reject_recovery CHECK (mode <> \'recovering\') NOT VALID',
        );

        try {
            try {
                $this->checkpointStore->getForPolling($lastReceivedAt->modify('+5 days'), 432_000);
                self::fail('The injected recovery constraint should fail the transaction.');
            } catch (\Throwable $exception) {
                self::assertStringContainsString('chk_test_reject_recovery', $exception->getMessage());
                $stored = $this->connection->fetchAssociative(
                    'SELECT checkpoint_update_id, checkpoint_receipt_sequence, epoch, mode FROM telegram_polling_checkpoint WHERE id = 1',
                );
                self::assertIsArray($stored);
                self::assertSame('90000', (string) $stored['checkpoint_update_id']);
                self::assertSame('1', (string) $stored['checkpoint_receipt_sequence']);
                self::assertSame('1', (string) $stored['epoch']);
                self::assertSame('normal', $stored['mode']);
            }
        } finally {
            $this->connection->executeStatement(
                'ALTER TABLE telegram_polling_checkpoint DROP CONSTRAINT chk_test_reject_recovery',
            );
        }
    }

    public function testFailedCheckpointAdvanceDoesNotCommitModeOrOffset(): void
    {
        $now = $this->date('2026-12-01 10:00:00');
        $this->checkpointStore->getForPolling($now, 432_000);
        $this->checkpointStore->recordDelivery(17, $now, 432_000);
        $this->completeInboxUpdate(17);
        $this->connection->executeStatement(
            'ALTER TABLE telegram_polling_checkpoint ADD CONSTRAINT chk_test_reject_normal CHECK (mode <> \'normal\') NOT VALID',
        );

        try {
            try {
                $this->checkpointStore->advance();
                self::fail('The injected checkpoint constraint should fail the transaction.');
            } catch (\Throwable $exception) {
                self::assertStringContainsString('chk_test_reject_normal', $exception->getMessage());
                $stored = $this->connection->fetchAssociative(
                    'SELECT checkpoint_update_id, checkpoint_receipt_sequence, epoch, mode FROM telegram_polling_checkpoint WHERE id = 1',
                );
                self::assertIsArray($stored);
                self::assertNull($stored['checkpoint_update_id']);
                self::assertSame('0', (string) $stored['checkpoint_receipt_sequence']);
                self::assertSame('1', (string) $stored['epoch']);
                self::assertSame('recovering', $stored['mode']);
            }
        } finally {
            $this->connection->executeStatement(
                'ALTER TABLE telegram_polling_checkpoint DROP CONSTRAINT chk_test_reject_normal',
            );
        }
    }

    public function testCleanupKeepsReceiptsAboveCheckpointAndDoesNotMutateCheckpoint(): void
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->completeDelivery(17, $now);
        $this->checkpointStore->recordDelivery(18, $now, 432_000);
        $this->checkpointStore->recordDelivery(90_000, $now, 432_000);
        $laterClaim = $this->inboxStore->claim(90_000)->claim;
        self::assertNotNull($laterClaim);
        self::assertTrue($this->inboxStore->markProcessed($laterClaim));
        $this->inboxStore->release($laterClaim);
        $before = $this->checkpointStore->advance();
        self::assertSame(17, $before->checkpointUpdateId);
        self::assertSame(1, $before->checkpointReceiptSequence);

        $cleanup = $this->checkpointStore->purgeCompletedBefore($now->modify('+8 days'), $now->modify('+8 days'));
        $after = $this->checkpointStore->getForPolling($now->modify('+1 second'), 432_000);

        self::assertSame(1, $cleanup->receiptsDeleted);
        self::assertSame(1, $cleanup->inboxRowsDeleted);
        self::assertSame(17, $after->checkpointUpdateId);
        self::assertSame(1, $after->checkpointReceiptSequence);
        self::assertSame($before->epoch, $after->epoch);
        self::assertSame($before->lastReceivedAt?->getTimestamp(), $after->lastReceivedAt?->getTimestamp());
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM telegram_update_delivery_receipts'));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM telegram_update_inbox'));
    }

    public function testQuarantineRetentionIsLongerThanCompletedInboxRetention(): void
    {
        $now = $this->date('2027-01-02 12:00:00');
        $oldQuarantineAt = $now->modify('-31 days');
        $recentQuarantineAt = $now->modify('-20 days');

        $this->checkpointStore->recordDelivery(11, $now, 432_000);
        $this->quarantineInboxUpdate(11);
        $this->connection->executeStatement(
            'UPDATE telegram_update_inbox SET quarantined_at = :quarantined_at WHERE update_id = 11',
            ['quarantined_at' => $this->checkpointState()->formatDateTime($oldQuarantineAt)],
        );
        $this->checkpointStore->advance();
        $this->checkpointStore->recordDelivery(12, $now, 432_000);
        $this->quarantineInboxUpdate(12);
        $this->connection->executeStatement(
            'UPDATE telegram_update_inbox SET quarantined_at = :quarantined_at WHERE update_id = 12',
            ['quarantined_at' => $this->checkpointState()->formatDateTime($recentQuarantineAt)],
        );
        $this->checkpointStore->advance();

        $cleanup = $this->checkpointStore->purgeCompletedBefore(
            $now->modify('-7 days'),
            $now->modify('-30 days'),
        );

        self::assertSame(1, $cleanup->inboxRowsDeleted);
        self::assertSame(1, $cleanup->quarantinedRowsDeleted);
        self::assertSame(1, $cleanup->receiptsDeleted);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM telegram_update_inbox'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM telegram_update_delivery_receipts'));
        self::assertSame(12, $this->checkpointStore->getForPolling($now, 432_000)->checkpointUpdateId);
    }

    public function testExpiredReplayPayloadIsClearedWhenCheckpointIsUnavailable(): void
    {
        $updateId = 13;
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $claim = $this->inboxStore->claim($updateId)->claim;
            self::assertNotNull($claim);
            $this->inboxStore->recordFailure(
                $claim,
                TelegramUpdateFailureClass::PROCESSING_ERROR,
                5,
                ['update_id' => $updateId, 'message' => ['text' => '/start']],
            );
            $this->inboxStore->release($claim);
        }
        $this->connection->executeStatement(
            "UPDATE telegram_update_inbox SET replay_payload_expires_at = clock_timestamp() - INTERVAL '1 second' WHERE update_id = :update_id",
            ['update_id' => $updateId],
        );

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $cleanup = $this->checkpointStore->purgeCompletedBefore($now, $now);

        self::assertSame(1, $cleanup->replayPayloadsDeleted);
        self::assertNull($this->connection->fetchOne(
            'SELECT replay_payload FROM telegram_update_inbox WHERE update_id = :update_id',
            ['update_id' => $updateId],
        ));
        self::assertNotNull($this->connection->fetchOne(
            'SELECT quarantined_at FROM telegram_update_inbox WHERE update_id = :update_id',
            ['update_id' => $updateId],
        ));
    }

    private function completeDelivery(int $updateId, DateTimeImmutable $receivedAt): void
    {
        $this->checkpointStore->recordDelivery($updateId, $receivedAt, 432_000);
        $this->completeInboxUpdate($updateId);
        $this->checkpointStore->advance();
    }

    private function completeInboxUpdate(int $updateId): void
    {
        $claim = $this->inboxStore->claim($updateId)->claim;
        self::assertNotNull($claim);
        self::assertTrue($this->inboxStore->markProcessed($claim));
        $this->inboxStore->release($claim);
    }

    private function quarantineInboxUpdate(int $updateId): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $claim = $this->inboxStore->claim($updateId)->claim;
            self::assertNotNull($claim);
            $failure = $this->inboxStore->recordFailure($claim, TelegramUpdateFailureClass::PROCESSING_ERROR, 5);
            self::assertSame($attempt, $failure->attemptCount);
            self::assertSame($attempt === 5, $failure->quarantined);
            $this->inboxStore->release($claim);
        }

    }

    private function checkpointState(): DoctrineTelegramPollingCheckpointState
    {
        return new DoctrineTelegramPollingCheckpointState();
    }

    private function date(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}
