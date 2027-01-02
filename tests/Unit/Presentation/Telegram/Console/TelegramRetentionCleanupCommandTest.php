<?php

namespace App\Tests\Unit\Presentation\Telegram\Console;

use App\Presentation\Telegram\Console\TelegramRetentionCleanupCommand;
use App\Presentation\Telegram\Inbox\TelegramPollingCheckpointStoreInterface;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxCleanupResult;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class TelegramRetentionCleanupCommandTest extends TestCase
{
    public function testPurgesWithConfiguredRetentionAndReportsOnlyCounts(): void
    {
        $now = new DateTimeImmutable('2026-12-27 12:00:00', new DateTimeZone('UTC'));
        $clock = $this->createMock(ClockInterface::class);
        $clock->expects(self::once())->method('now')->willReturn($now);
        $store = $this->createMock(TelegramPollingCheckpointStoreInterface::class);
        $store->expects(self::once())
            ->method('purgeCompletedBefore')
            ->with($now->modify('-7 days'), $now->modify('-30 days'))
            ->willReturn(new TelegramUpdateInboxCleanupResult(5, 5, 2, 3));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            'Telegram update retention cleanup completed',
            [
                'inbox_rows_deleted' => 5,
                'receipts_deleted' => 5,
                'quarantined_rows_deleted' => 2,
                'replay_payloads_deleted' => 3,
            ],
        );

        $command = new TelegramRetentionCleanupCommand($store, $clock, $logger, 7, 30);
        $tester = new CommandTester($command);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame(
            'Deleted 5 completed inbox rows (2 quarantined), 3 replay payloads and 5 receipts.',
            trim($tester->getDisplay()),
        );
    }
}
