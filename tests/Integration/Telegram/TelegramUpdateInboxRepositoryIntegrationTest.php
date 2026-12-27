<?php

declare(strict_types=1);

namespace App\Tests\Integration\Telegram;

use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\TelegramUpdateRouter;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxClaimStatus;
use App\Presentation\Telegram\Infrastructure\Persistence\Doctrine\DoctrineTelegramUpdateInboxStore;
use App\Presentation\Telegram\TelegramPollingState;
use App\Presentation\Telegram\TelegramUpdateProcessingResult;
use App\Presentation\Telegram\TelegramUpdateProcessor;
use App\Tests\Integration\PostgreSql\PostgreSqlTestDatabase;
use App\Tests\Integration\PostgreSql\ConcurrentPostgreSqlOperations;
use App\Tests\Integration\PostgreSql\PostgreSqlOperationContext;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;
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

    public function testLatestReceivedUpdateUsesTimestampThenIdentifierRegardlessOfProcessingState(): void
    {
        $this->insertUpdate(90_000, '2026-11-01 10:00:00', '2026-11-01 10:00:01');
        $this->insertUpdate(17, '2026-12-01 10:00:00', '2026-12-01 10:00:01');
        $this->insertUpdate(18, '2026-12-01 11:00:00', '2026-12-01 11:00:01');
        $this->insertUpdate(19, '2026-12-01 11:00:00');

        $latestUpdate = $this->store->getLatestReceivedUpdate();

        self::assertNotNull($latestUpdate);
        self::assertSame(19, $latestUpdate->updateId);
        self::assertSame(
            19,
            (new TelegramPollingState($latestUpdate->updateId, $latestUpdate->receivedAt))->nextOffset(
                new DateTimeImmutable('2026-12-02 00:00:00', new DateTimeZone('UTC')),
            ),
        );
    }

    public function testClaimReturnsProcessingStateAndCompletedUpdatesAreDuplicates(): void
    {
        $claimResult = $this->store->claim(123);
        self::assertSame(TelegramUpdateInboxClaimStatus::CLAIMED, $claimResult->status);
        $claim = $claimResult->claim;
        self::assertNotNull($claim);

        $latestUpdate = $this->store->getLatestReceivedUpdate();
        self::assertNotNull($latestUpdate);
        self::assertSame(123, $latestUpdate->updateId);
        self::assertNull($latestUpdate->processedAt);

        self::assertTrue($this->store->markProcessed($claim));
        $this->store->release($claim);

        self::assertSame(TelegramUpdateInboxClaimStatus::PROCESSED, $this->store->claim(123)->status);
        self::assertNotNull($this->store->getLatestReceivedUpdate()?->processedAt);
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

    public function testFailureAfterAnEffectLeavesTheUpdateRetryableAfterLeaseExpiry(): void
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
        );

        try {
            $failedProcessor->process($update);
            self::fail('The simulated failure should propagate.');
        } catch (RuntimeException $exception) {
            self::assertSame('Failure after the effect.', $exception->getMessage());
        }

        self::assertNull($this->store->getLatestReceivedUpdate()?->processedAt);
        $this->connection->executeStatement(
            "UPDATE telegram_update_inbox SET lease_expires_at = clock_timestamp() - INTERVAL '1 second' WHERE update_id = 987",
        );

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
        );

        self::assertSame(TelegramUpdateProcessingResult::PROCESSED, $retryProcessor->process($update));
        self::assertSame(2, $effectCount);
        self::assertNotNull($this->store->getLatestReceivedUpdate()?->processedAt);
    }

    private function insertUpdate(int $updateId, string $receivedAt, ?string $processedAt = null): void
    {
        $this->connection->insert('telegram_update_inbox', [
            'id' => Uuid::v7()->toRfc4122(),
            'update_id' => $updateId,
            'received_at' => (new DateTimeImmutable($receivedAt, new DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
            'processed_at' => $processedAt === null
                ? null
                : (new DateTimeImmutable($processedAt, new DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
        ]);
    }
}
