<?php

declare(strict_types=1);

namespace App\Tests\Integration\Telegram;

use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\TelegramUpdateRouter;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxClaimStatus;
use App\Presentation\Telegram\Inbox\TelegramUpdateFailureClass;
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

    public function testFifthFailureQuarantinesUpdateAndMakesItVisibleWithoutPayload(): void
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
        self::assertSame(5, (int) $this->connection->fetchOne(
            'SELECT failure_attempt_count FROM telegram_update_inbox WHERE update_id = 654',
        ));
        self::assertFalse($this->connection->fetchOne(
            "SELECT column_name FROM information_schema.columns WHERE table_name = 'telegram_update_inbox' AND column_name = 'payload'",
        ));
    }
}
