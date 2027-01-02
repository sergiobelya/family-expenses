<?php

declare(strict_types=1);

namespace App\Tests\Integration\Telegram;

use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\TelegramUpdateRouter;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxClaimStatus;
use App\Presentation\Telegram\Inbox\TelegramUpdateFailureClass;
use App\Presentation\Telegram\Infrastructure\Persistence\Doctrine\DoctrineTelegramPollingCheckpointState;
use App\Presentation\Telegram\Infrastructure\Persistence\Doctrine\DoctrineTelegramPollingCheckpointStore;
use App\Presentation\Telegram\Infrastructure\Persistence\Doctrine\DoctrineTelegramUpdateInboxStore;
use App\Presentation\Telegram\TelegramUpdateProcessingResult;
use App\Presentation\Telegram\TelegramUpdateProcessor;
use App\Tests\Fixtures\InMemoryTelegramChatFenceCoordinator;
use App\Tests\Integration\PostgreSql\PostgreSqlTestDatabase;
use App\Tests\Integration\PostgreSql\ConcurrentPostgreSqlOperations;
use App\Tests\Integration\PostgreSql\PostgreSqlOperationContext;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use RuntimeException;

final class TelegramUpdateInboxRepositoryIntegrationTest extends PostgreSqlIntegrationTestCase
{
    private Connection $connection;

    private DoctrineTelegramUpdateInboxStore $store;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = $this->database()->connection();
        $this->store = new DoctrineTelegramUpdateInboxStore($this->connection, 300);
    }

    public function testClaimReturnsProcessingStateAndCompletedUpdatesAreDuplicates(): void
    {
        $claimResult = $this->store->claim(123);
        self::assertSame(TelegramUpdateInboxClaimStatus::CLAIMED, $claimResult->status);
        $claim = $claimResult->claim;
        self::assertNotNull($claim);

        self::assertTrue($this->store->markProcessed($claim));
        $this->store->release($claim);

        self::assertSame(TelegramUpdateInboxClaimStatus::PROCESSED, $this->store->claim(123)->status);
    }

    public function testEarlyRetryReleaseAllowsImmediateClaimAfterChatLockContention(): void
    {
        $firstClaim = $this->store->claim(456)->claim;
        self::assertNotNull($firstClaim);

        $this->store->releaseForRetry($firstClaim);
        $retryClaimResult = $this->store->claim(456);

        self::assertSame(TelegramUpdateInboxClaimStatus::CLAIMED, $retryClaimResult->status);
        self::assertNotSame($firstClaim->claimToken, $retryClaimResult->claim?->claimToken);
        self::assertNotNull($retryClaimResult->claim);
        $this->store->release($retryClaimResult->claim);
    }

    public function testConcurrentClaimsGrantOnlyOneOwner(): void
    {
        $operations = new ConcurrentPostgreSqlOperations($this->database());
        $claim = static function (Connection $connection, PostgreSqlOperationContext $context): array {
            $result = (new DoctrineTelegramUpdateInboxStore($connection, 300))->claim(456);

            return ['status' => $result->status->name];
        };

        $results = $operations->run($claim, $claim);
        $statuses = [$results['first']['status'], $results['second']['status']];
        sort($statuses);

        self::assertSame([
            TelegramUpdateInboxClaimStatus::CLAIMED->name,
            TelegramUpdateInboxClaimStatus::IN_PROGRESS->name,
        ], $statuses);
    }

    public function testExpiredLeaseCanBeClaimedByANewOwnerAndRejectsTheStaleOwner(): void
    {
        $firstConnection = PostgreSqlTestDatabase::connect($this->database()->connectionUrl())->connection();
        $firstStore = new DoctrineTelegramUpdateInboxStore($firstConnection, 300);
        $firstClaim = $firstStore->claim(789)->claim;
        self::assertNotNull($firstClaim);

        $firstConnection->executeStatement(
            "UPDATE telegram_update_inbox SET lease_expires_at = clock_timestamp() - INTERVAL '1 second' WHERE update_id = 789",
        );
        self::assertSame(TelegramUpdateInboxClaimStatus::IN_PROGRESS, $this->store->claim(789)->status);
        $firstConnection->close();

        $recovered = $this->store->claim(789);
        self::assertSame(TelegramUpdateInboxClaimStatus::CLAIMED, $recovered->status);
        $recoveredClaim = $recovered->claim;
        self::assertNotNull($recoveredClaim);
        self::assertNotSame($firstClaim->claimToken, $recoveredClaim->claimToken);
        self::assertFalse($this->store->markProcessed($firstClaim));
        self::assertTrue($this->store->markProcessed($recoveredClaim));
        $this->store->release($recoveredClaim);
    }

    public function testFailureAfterAnEffectLeavesTheUpdateRetryable(): void
    {
        $update = TelegramUpdate::fromArray([
            'update_id' => 987,
            'message' => [
                'message_id' => 1,
                'chat' => ['id' => 111, 'type' => 'private'],
                'from' => ['id' => 222],
                'text' => '/start',
            ],
        ]);
        $effectCount = 0;
        $failingRouter = $this->createMock(TelegramUpdateRouter::class);
        $failingRouter->expects(self::once())
            ->method('route')
            ->with($update)
            ->willReturnCallback(static function () use (&$effectCount): void {
                $effectCount++;
                throw new RuntimeException('Failure after the effect.');
            });
        $failedProcessor = new TelegramUpdateProcessor(
            $failingRouter,
            $this->store,
            $this->createMock(TelegramApiClientInterface::class),
            new InMemoryTelegramChatFenceCoordinator(),
            new NullLogger(),
            5,
        );

        self::assertSame(TelegramUpdateProcessingResult::RETRYABLE_FAILURE, $failedProcessor->process($update));
        self::assertSame(1, (int) $this->connection->fetchOne(
            'SELECT failure_attempt_count FROM telegram_update_inbox WHERE update_id = 987',
        ));

        $retryRouter = $this->createMock(TelegramUpdateRouter::class);
        $retryRouter->expects(self::once())
            ->method('route')
            ->with($update)
            ->willReturnCallback(static function () use (&$effectCount): void {
                $effectCount++;
            });
        $retryProcessor = new TelegramUpdateProcessor(
            $retryRouter,
            $this->store,
            $this->createMock(TelegramApiClientInterface::class),
            new InMemoryTelegramChatFenceCoordinator(),
            new NullLogger(),
            5,
        );

        self::assertSame(TelegramUpdateProcessingResult::PROCESSED, $retryProcessor->process($update));
        self::assertSame(2, $effectCount);
        self::assertSame(TelegramUpdateInboxClaimStatus::PROCESSED, $this->store->claim(987)->status);
    }

    public function testFifthFailureQuarantinesUpdateAndListsMetadataWithoutPayloadAccess(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $claimResult = $this->store->claim(654);
            self::assertSame(TelegramUpdateInboxClaimStatus::CLAIMED, $claimResult->status);
            self::assertNotNull($claimResult->claim);

            $failure = $this->store->recordFailure(
                $claimResult->claim,
                TelegramUpdateFailureClass::PROCESSING_ERROR,
                5,
            );
            self::assertSame($attempt, $failure->attemptCount);
            self::assertSame($attempt === 5, $failure->quarantined);
            $this->store->release($claimResult->claim);
        }

        self::assertSame(TelegramUpdateInboxClaimStatus::QUARANTINED, $this->store->claim(654)->status);
        $quarantined = $this->store->findQuarantined(50);
        self::assertCount(1, $quarantined);
        self::assertSame(654, $quarantined[0]->updateId);
        self::assertSame(5, $quarantined[0]->attemptCount);
        self::assertSame(TelegramUpdateFailureClass::PROCESSING_ERROR, $quarantined[0]->failureClass);
        self::assertSame(TelegramUpdateFailureClass::PROCESSING_ERROR->sanitizedError(), $quarantined[0]->sanitizedError);
        self::assertArrayNotHasKey('replayPayload', get_object_vars($quarantined[0]));
        self::assertSame(5, (int) $this->connection->fetchOne(
            'SELECT failure_attempt_count FROM telegram_update_inbox WHERE update_id = 654',
        ));
        self::assertNull($this->connection->fetchOne(
            'SELECT replay_payload FROM telegram_update_inbox WHERE update_id = 654',
        ));
    }

    public function testQuarantinedUpdateRetainsAReplayPayload(): void
    {
        $payload = [
            'update_id' => 741,
            'message' => [
                'message_id' => 9,
                'chat' => ['id' => 111, 'type' => 'private'],
                'from' => ['id' => 222],
                'text' => '/start',
            ],
        ];

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $claim = $this->store->claim(741)->claim;
            self::assertNotNull($claim);
            $this->store->recordFailure($claim, TelegramUpdateFailureClass::PROCESSING_ERROR, 5, $payload);
            $this->store->release($claim);
        }

        $stored = $this->connection->fetchAssociative(
            'SELECT replay_payload, replay_payload_expires_at FROM telegram_update_inbox WHERE update_id = :update_id',
            ['update_id' => 741],
        );

        self::assertIsArray($stored);
        self::assertEquals($payload, json_decode((string) $stored['replay_payload'], true));
        self::assertNotNull($stored['replay_payload_expires_at']);

        $replay = $this->store->claimQuarantinedForReplay(741);
        self::assertNotNull($replay);
        self::assertEquals($payload, $replay->payload);
        self::assertTrue($this->store->markProcessed($replay->claim));
        $this->store->release($replay->claim);
        self::assertNull($this->connection->fetchOne(
            'SELECT replay_payload FROM telegram_update_inbox WHERE update_id = 741',
        ));
        self::assertNull($this->connection->fetchOne(
            'SELECT quarantined_at FROM telegram_update_inbox WHERE update_id = 741',
        ));
    }

    public function testRetryableReplayKeepsPayloadQuarantinedForAnotherAttempt(): void
    {
        $payload = [
            'update_id' => 743,
            'message' => ['message_id' => 1, 'chat' => ['id' => 111, 'type' => 'private'], 'text' => '/start'],
        ];
        $this->quarantineWithPayload(743, $payload);
        $this->connection->executeStatement(
            "UPDATE telegram_update_inbox SET claim_token = '11111111-1111-4111-8111-111111111111', lease_expires_at = clock_timestamp() - INTERVAL '1 second' WHERE update_id = :update_id",
            ['update_id' => 743],
        );

        $replay = $this->store->claimQuarantinedForReplay(743);
        self::assertNotNull($replay);
        self::assertEquals($payload, $replay->payload);
        self::assertNull($this->store->claimQuarantinedForReplay(743));
        self::assertFalse($this->store->discardQuarantinedPayload(743));
        $this->store->releaseForRetry($replay->claim);

        $stored = $this->connection->fetchAssociative(
            'SELECT replay_payload, quarantined_at, claim_token FROM telegram_update_inbox WHERE update_id = :update_id',
            ['update_id' => 743],
        );
        self::assertIsArray($stored);
        self::assertEquals($payload, json_decode((string) $stored['replay_payload'], true));
        self::assertNotNull($stored['quarantined_at']);
        self::assertNull($stored['claim_token']);
    }

    public function testFailedReplayCanUpdateQuarantinePayload(): void
    {
        $payload = [
            'update_id' => 744,
            'message' => ['message_id' => 1, 'chat' => ['id' => 111, 'type' => 'private'], 'text' => '/start'],
        ];
        $this->quarantineWithPayload(744, $payload);
        $this->connection->executeStatement(
            "UPDATE telegram_update_inbox SET replay_payload_expires_at = clock_timestamp() + INTERVAL '1 day' WHERE update_id = :update_id",
            ['update_id' => 744],
        );
        $originalExpiry = $this->connection->fetchOne(
            'SELECT replay_payload_expires_at FROM telegram_update_inbox WHERE update_id = :update_id',
            ['update_id' => 744],
        );
        $replay = $this->store->claimQuarantinedForReplay(744);
        self::assertNotNull($replay);

        $failure = $this->store->recordFailure(
            $replay->claim,
            TelegramUpdateFailureClass::PROCESSING_ERROR,
            5,
            $payload,
        );
        $this->store->release($replay->claim);

        self::assertTrue($failure->quarantined);
        self::assertSame(6, $failure->attemptCount);
        self::assertSame(TelegramUpdateInboxClaimStatus::QUARANTINED, $this->store->claim(744)->status);
        $stored = $this->connection->fetchAssociative(
            'SELECT replay_payload, replay_payload_expires_at FROM telegram_update_inbox WHERE update_id = :update_id',
            ['update_id' => 744],
        );
        self::assertIsArray($stored);
        self::assertEquals($payload, json_decode((string) $stored['replay_payload'], true));
        self::assertSame($originalExpiry, $stored['replay_payload_expires_at']);
    }

    public function testExpiredPayloadIsNotRestoredAfterFailedReplay(): void
    {
        $updateId = 745;
        $payload = [
            'update_id' => $updateId,
            'message' => ['message_id' => 1, 'chat' => ['id' => 111, 'type' => 'private'], 'text' => '/start'],
        ];
        $this->quarantineWithPayload($updateId, $payload);

        $replay = $this->store->claimQuarantinedForReplay($updateId);
        self::assertNotNull($replay);

        $this->connection->executeStatement(
            "UPDATE telegram_update_inbox SET replay_payload_expires_at = clock_timestamp() - INTERVAL '1 second' WHERE update_id = :update_id",
            ['update_id' => $updateId],
        );
        $cleanup = new DoctrineTelegramPollingCheckpointStore(
            $this->connection,
            new DoctrineTelegramPollingCheckpointState(),
        );
        $cleanupResult = $cleanup->purgeCompletedBefore(
            new \DateTimeImmutable('-7 days'),
            new \DateTimeImmutable('-30 days'),
        );

        self::assertSame(1, $cleanupResult->replayPayloadsDeleted);
        $failure = $this->store->recordFailure(
            $replay->claim,
            TelegramUpdateFailureClass::PROCESSING_ERROR,
            5,
            $payload,
        );
        $this->store->release($replay->claim);

        self::assertTrue($failure->quarantined);
        $stored = $this->connection->fetchAssociative(
            'SELECT replay_payload, replay_payload_expires_at, quarantined_at FROM telegram_update_inbox WHERE update_id = :update_id',
            ['update_id' => $updateId],
        );
        self::assertIsArray($stored);
        self::assertNull($stored['replay_payload']);
        self::assertNull($stored['replay_payload_expires_at']);
        self::assertNotNull($stored['quarantined_at']);
    }

    public function testDiscardClearsOnlyTheQuarantinedPayload(): void
    {
        $this->quarantineWithPayload(742, [
            'update_id' => 742,
            'message' => ['message_id' => 1, 'chat' => ['id' => 111, 'type' => 'private'], 'text' => '/start'],
        ]);

        self::assertTrue($this->store->discardQuarantinedPayload(742));
        self::assertNull($this->connection->fetchOne(
            'SELECT replay_payload FROM telegram_update_inbox WHERE update_id = 742',
        ));
        self::assertNotNull($this->connection->fetchOne(
            'SELECT quarantined_at FROM telegram_update_inbox WHERE update_id = 742',
        ));
        self::assertSame(TelegramUpdateInboxClaimStatus::QUARANTINED, $this->store->claim(742)->status);
    }

    /** @param array<string, mixed> $payload */
    private function quarantineWithPayload(int $updateId, array $payload): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $claim = $this->store->claim($updateId)->claim;
            self::assertNotNull($claim);
            $this->store->recordFailure($claim, TelegramUpdateFailureClass::PROCESSING_ERROR, 5, $payload);
            $this->store->release($claim);
        }
    }
}
