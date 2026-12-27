<?php

namespace App\Tests\Unit\Presentation\Telegram\Console;

use App\Presentation\Telegram\Inbox\TelegramUpdateInboxEntry;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxStoreInterface;
use App\Presentation\Telegram\Console\PollTelegramUpdatesCommand;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\TelegramUpdateProcessor;
use App\Presentation\Telegram\TelegramUpdateProcessingResult;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class PollTelegramUpdatesCommandTest extends TestCase
{
    public function testLongPollingDoesNotRequireWebhookSecret(): void
    {
        $client = new FakeTelegramApiClient([[['update_id' => 1]]]);
        $processor = $this->createMock(TelegramUpdateProcessor::class);
        $processor->expects(self::once())
            ->method('process')
            ->willThrowException(new RuntimeException('Stop after first polled update.'));
        $command = $this->command($client, null, $processor, $this->clock($this->date('2026-12-10 12:00:00')));

        self::assertSame(Command::FAILURE, (new CommandTester($command))->execute([]));
        self::assertSame([null], $client->requestedOffsets);
    }

    public function testQuietRecoveryStaysOffsetlessAfterEmptyResponseAndUsesLowerIdentifier(): void
    {
        $now = $this->date('2026-12-10 12:00:00');
        $oldUpdate = $this->processedUpdate(90_000, $now->modify('-6 days'));
        $client = new FakeTelegramApiClient([
            [],
            new RuntimeException('Temporary Telegram API failure.'),
            [['update_id' => 17]],
            [['update_id' => 90_002]],
        ]);
        $processor = $this->processor(static function (TelegramUpdate $update): TelegramUpdateProcessingResult {
            if ($update->updateId === 90_002) {
                throw new RuntimeException('Stop after checking the resumed offset.');
            }

            return TelegramUpdateProcessingResult::PROCESSED;
        });
        $command = $this->command($client, $oldUpdate, $processor, $this->clock($now));

        self::assertSame(Command::FAILURE, (new CommandTester($command))->execute([]));
        self::assertSame([null, null, null, 18], $client->requestedOffsets);
    }

    public function testQuietRecoveryStartsDuringPollingAndEndsAfterDurableProcessing(): void
    {
        $now = $this->date('2026-12-10 12:00:00');
        $oldUpdate = $this->processedUpdate(90_000, $now->modify('-4 days -23 hours'));
        $client = new FakeTelegramApiClient([
            [],
            [['update_id' => 17]],
            [['update_id' => 90_002]],
        ]);
        $processor = $this->processor(static function (TelegramUpdate $update): TelegramUpdateProcessingResult {
            if ($update->updateId === 90_002) {
                throw new RuntimeException('Stop after recovery has exited.');
            }

            return TelegramUpdateProcessingResult::PROCESSED;
        });
        $clock = $this->clockSequence($now, $now->modify('+1 hour'));
        $command = $this->command($client, $oldUpdate, $processor, $clock);

        self::assertSame(Command::FAILURE, (new CommandTester($command))->execute([]));
        self::assertSame([90_001, null, 18], $client->requestedOffsets);
    }

    public function testRestartUsesLatestProcessedLowerIdentifier(): void
    {
        $now = $this->date('2026-12-10 12:00:00');
        $latestUpdate = $this->processedUpdate(17, $now);
        $client = new FakeTelegramApiClient([
            [['update_id' => 18]],
            [['update_id' => 19]],
        ]);
        $processor = $this->processor(static function (TelegramUpdate $update): TelegramUpdateProcessingResult {
            if ($update->updateId === 19) {
                throw new RuntimeException('Stop after checking the restart offset.');
            }

            return TelegramUpdateProcessingResult::PROCESSED;
        });
        $command = $this->command($client, $latestUpdate, $processor, $this->clock($now));

        self::assertSame(Command::FAILURE, (new CommandTester($command))->execute([]));
        self::assertSame([18, 19], $client->requestedOffsets);
    }

    public function testRestartRequestsRecordedButUnprocessedUpdateAgain(): void
    {
        $now = $this->date('2026-12-10 12:00:00');
        $repository = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $latestUpdate = null;
        $repository->method('getLatestReceivedUpdate')->willReturnCallback(
            static function () use (&$latestUpdate): ?TelegramUpdateInboxEntry {
                return $latestUpdate;
            },
        );
        $firstClient = new FakeTelegramApiClient([
            [['update_id' => 17]],
        ]);
        $firstProcessor = $this->createMock(TelegramUpdateProcessor::class);
        $firstProcessor->expects(self::once())
            ->method('process')
            ->willReturnCallback(static function (TelegramUpdate $update) use (&$latestUpdate, $now): never {
                $latestUpdate = new TelegramUpdateInboxEntry($update->updateId, $now, null);
                throw new RuntimeException('Crash after recording but before processing.');
            });
        $firstCommand = new PollTelegramUpdatesCommand(
            $firstClient,
            $firstProcessor,
            $repository,
            $this->clock($now),
            new NullLogger(),
        );

        self::assertSame(Command::FAILURE, (new CommandTester($firstCommand))->execute([]));
        self::assertSame([null], $firstClient->requestedOffsets);

        $retryClient = new FakeTelegramApiClient([
            [['update_id' => 17]],
            [['update_id' => 18]],
        ]);
        $retryProcessor = $this->processor(static function (TelegramUpdate $update) use (&$latestUpdate, $now): TelegramUpdateProcessingResult {
            if ($update->updateId === 18) {
                throw new RuntimeException('Stop after the retried update was processed.');
            }

            $latestUpdate = new TelegramUpdateInboxEntry($update->updateId, $now, $now);

            return TelegramUpdateProcessingResult::PROCESSED;
        });
        $command = new PollTelegramUpdatesCommand(
            $retryClient,
            $retryProcessor,
            $repository,
            $this->clock($now),
            new NullLogger(),
        );

        self::assertSame(Command::FAILURE, (new CommandTester($command))->execute([]));
        self::assertSame([17, 18], $retryClient->requestedOffsets);
    }

    public function testJustUnderQuietPeriodAndIncreasingIdentifiersUseNormalOffsets(): void
    {
        $now = $this->date('2026-12-10 12:00:00');
        $recentUpdate = $this->processedUpdate(17, $now->modify('-5 days +1 second'));
        $client = new FakeTelegramApiClient([
            [['update_id' => 18]],
            [['update_id' => 19]],
        ]);
        $processor = $this->processor(static function (TelegramUpdate $update): TelegramUpdateProcessingResult {
            if ($update->updateId === 19) {
                throw new RuntimeException('Stop after checking increasing identifiers.');
            }

            return TelegramUpdateProcessingResult::PROCESSED;
        });
        $command = $this->command($client, $recentUpdate, $processor, $this->clock($now));

        self::assertSame(Command::FAILURE, (new CommandTester($command))->execute([]));
        self::assertSame([18, 19], $client->requestedOffsets);
    }

    public function testDoesNotAdvanceOffsetWhileAnotherClaimIsActive(): void
    {
        $client = new FakeTelegramApiClient([
            [['update_id' => 17]],
            [['update_id' => 17]],
            [['update_id' => 18]],
        ]);
        $results = [
            TelegramUpdateProcessingResult::IN_PROGRESS,
            TelegramUpdateProcessingResult::PROCESSED,
        ];
        $processor = $this->processor(static function (TelegramUpdate $update) use (&$results): TelegramUpdateProcessingResult {
            if ($update->updateId === 18) {
                throw new RuntimeException('Stop after confirming the retried offset.');
            }

            return array_shift($results) ?? throw new RuntimeException('Unexpected repeated update.');
        });
        $command = $this->command($client, null, $processor, $this->clock($this->date('2026-12-10 12:00:00')));

        self::assertSame(Command::FAILURE, (new CommandTester($command))->execute([]));
        self::assertSame([null, null, 18], $client->requestedOffsets);
    }

    private function command(
        FakeTelegramApiClient $client,
        ?TelegramUpdateInboxEntry $latestUpdate,
        TelegramUpdateProcessor $processor,
        ClockInterface $clock,
    ): PollTelegramUpdatesCommand {
        $repository = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $repository->method('getLatestReceivedUpdate')->willReturn($latestUpdate);

        return new PollTelegramUpdatesCommand($client, $processor, $repository, $clock, new NullLogger());
    }

    /** @param callable(TelegramUpdate): TelegramUpdateProcessingResult $process */
    private function processor(callable $process): TelegramUpdateProcessor
    {
        $processor = $this->createMock(TelegramUpdateProcessor::class);
        $processor->method('process')->willReturnCallback($process);

        return $processor;
    }

    private function clock(DateTimeImmutable $now): ClockInterface
    {
        $clock = $this->createMock(ClockInterface::class);
        $clock->method('now')->willReturn($now);

        return $clock;
    }

    private function clockSequence(DateTimeImmutable $first, DateTimeImmutable $second): ClockInterface
    {
        $times = [$first, $second];
        $clock = $this->createMock(ClockInterface::class);
        $clock->method('now')->willReturnCallback(static function () use (&$times, $second): DateTimeImmutable {
            return array_shift($times) ?? $second;
        });

        return $clock;
    }

    private function processedUpdate(int $updateId, DateTimeImmutable $receivedAt): TelegramUpdateInboxEntry
    {
        return new TelegramUpdateInboxEntry($updateId, $receivedAt, $receivedAt);
    }

    private function date(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date, new DateTimeZone('UTC'));
    }
}
