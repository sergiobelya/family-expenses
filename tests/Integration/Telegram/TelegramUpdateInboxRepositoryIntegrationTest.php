<?php

declare(strict_types=1);

namespace App\Tests\Integration\Telegram;

use App\Presentation\Telegram\Infrastructure\Persistence\Doctrine\DoctrineTelegramUpdateInboxStore;
use App\Presentation\Telegram\Infrastructure\Persistence\Doctrine\Entity\TelegramUpdateInbox;
use App\Presentation\Telegram\TelegramPollingState;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

final class TelegramUpdateInboxRepositoryIntegrationTest extends PostgreSqlIntegrationTestCase
{
    private EntityManagerInterface $entityManager;

    private DoctrineTelegramUpdateInboxStore $store;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $entityManager = static::getContainer()->get('doctrine')->getManager();
        if (!$entityManager instanceof EntityManagerInterface) {
            throw new RuntimeException('The configured manager is not a Doctrine ORM entity manager.');
        }

        $this->entityManager = $entityManager;
        $this->store = new DoctrineTelegramUpdateInboxStore($entityManager);
    }

    public function testLatestReceivedUpdateUsesTimestampThenIdentifierRegardlessOfProcessingState(): void
    {
        $oldHighIdentifier = $this->processedUpdate(90_000, '2026-11-01 10:00:00');
        $newLowIdentifier = $this->processedUpdate(17, '2026-12-01 10:00:00');
        $sameTimestampLowerIdentifier = $this->processedUpdate(18, '2026-12-01 11:00:00');
        $sameTimestampHigherIdentifier = new TelegramUpdateInbox(
            19,
            now: new DateTimeImmutable('2026-12-01 11:00:00', new DateTimeZone('UTC')),
        );
        $this->entityManager->persist($oldHighIdentifier);
        $this->entityManager->persist($newLowIdentifier);
        $this->entityManager->persist($sameTimestampLowerIdentifier);
        $this->entityManager->persist($sameTimestampHigherIdentifier);
        $this->entityManager->flush();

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

    public function testStoreReturnsProcessingStateWithoutExposingDoctrineEntity(): void
    {
        self::assertTrue($this->store->recordIfUnprocessed(123));

        $latestUpdate = $this->store->getLatestReceivedUpdate();
        self::assertNotNull($latestUpdate);
        self::assertSame(123, $latestUpdate->updateId);
        self::assertNull($latestUpdate->processedAt);

        $this->store->markProcessed(123);

        self::assertFalse($this->store->recordIfUnprocessed(123));
        self::assertNotNull($this->store->getLatestReceivedUpdate()?->processedAt);
    }

    private function processedUpdate(int $updateId, string $receivedAt): TelegramUpdateInbox
    {
        $receivedAt = new DateTimeImmutable($receivedAt, new DateTimeZone('UTC'));
        $inbox = new TelegramUpdateInbox($updateId, now: $receivedAt);
        $inbox->markAsProcessed($receivedAt);

        return $inbox;
    }
}
