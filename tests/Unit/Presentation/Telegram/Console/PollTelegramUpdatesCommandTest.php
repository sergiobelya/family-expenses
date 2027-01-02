<?php

namespace App\Tests\Unit\Presentation\Telegram\Console;

use App\Presentation\Telegram\Console\PollTelegramUpdatesCommand;
use App\Presentation\Telegram\Console\Sleeper\SleeperInterface;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Inbox\TelegramPollingCheckpoint;
use App\Presentation\Telegram\Inbox\TelegramPollingCheckpointStoreInterface;
use App\Presentation\Telegram\Inbox\TelegramPollingMode;
use App\Presentation\Telegram\TelegramUpdateProcessor;
use App\Presentation\Telegram\TelegramUpdateProcessingResult;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\MockObject\MockObject;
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
        $checkpoint = $this->recoveringCheckpoint(1);
        $store = $this->pollingStore([$checkpoint]);
        $store->expects(self::once())->method('recordDelivery')->willReturn($checkpoint);
        $processor = $this->createMock(TelegramUpdateProcessor::class);
        $processor->expects(self::once())
            ->method('processPayload')
            ->willReturn(TelegramUpdateProcessingResult::RETRYABLE_FAILURE);
        $command = $this->command($client, $store, $processor, $this->clock($this->date('2026-12-10 12:00:00')));

        self::assertSame(Command::SUCCESS, (new CommandTester($command))->execute(['--max-cycles' => '1']));
        self::assertSame([null], $client->requestedOffsets);
    }

    public function testQuietRecoveryStaysOffsetlessAfterEmptyResponseAndUsesLowerIdentifier(): void
    {
        $now = $this->date('2026-12-10 12:00:00');
        $client = new FakeTelegramApiClient([
            [],
            new RuntimeException('Temporary Telegram API failure.'),
            [['update_id' => 17]],
            [['update_id' => 90_002]],
        ]);
        $recovering = $this->recoveringCheckpoint(2);
        $normal = $this->normalCheckpoint(17, 1, $now);
        $store = $this->pollingStore([$recovering, $recovering, $recovering, $normal]);
        $store->expects(self::exactly(2))->method('recordDelivery')->willReturnOnConsecutiveCalls($recovering, $normal);
        $store->expects(self::once())->method('advance')->willReturn($normal);
        $processor = $this->processor(static function (array $payload): TelegramUpdateProcessingResult {
            return (int) $payload['update_id'] === 90_002
                ? TelegramUpdateProcessingResult::RETRYABLE_FAILURE
                : TelegramUpdateProcessingResult::PROCESSED;
        });
        $command = $this->command($client, $store, $processor, $this->clock($now));

        self::assertSame(Command::SUCCESS, (new CommandTester($command))->execute(['--max-cycles' => '4']));
        self::assertSame([null, null, null, 18], $client->requestedOffsets);
    }

    public function testRestartUsesDurableCheckpointUpdateId(): void
    {
        $now = $this->date('2026-12-10 12:00:00');
        $client = new FakeTelegramApiClient([
            [['update_id' => 18]],
            [['update_id' => 19]],
        ]);
        $afterFirst = $this->normalCheckpoint(17, 1, $now);
        $afterSecond = $this->normalCheckpoint(18, 2, $now);
        $store = $this->pollingStore([$afterFirst, $afterSecond]);
        $store->expects(self::exactly(2))->method('recordDelivery')->willReturnOnConsecutiveCalls($afterFirst, $afterSecond);
        $store->expects(self::once())->method('advance')->willReturn($afterSecond);
        $processor = $this->processor(static function (array $payload): TelegramUpdateProcessingResult {
            return (int) $payload['update_id'] === 19
                ? TelegramUpdateProcessingResult::RETRYABLE_FAILURE
                : TelegramUpdateProcessingResult::PROCESSED;
        });
        $command = $this->command($client, $store, $processor, $this->clock($now));

        self::assertSame(Command::SUCCESS, (new CommandTester($command))->execute(['--max-cycles' => '2']));
        self::assertSame([18, 19], $client->requestedOffsets);
    }

    public function testRestartRequestsRecordedButUnprocessedUpdateAgain(): void
    {
        $now = $this->date('2026-12-10 12:00:00');
        $recovery = $this->recoveringCheckpoint(1);
        $repository = $this->pollingStore([$recovery]);
        $repository->expects(self::once())->method('recordDelivery')->willReturn($recovery);
        $firstClient = new FakeTelegramApiClient([
            [['update_id' => 17]],
        ]);
        $firstProcessor = $this->createMock(TelegramUpdateProcessor::class);
        $firstProcessor->expects(self::once())
            ->method('processPayload')
            ->willReturnCallback(static function (): never {
                throw new RuntimeException('Crash after recording but before processing.');
            });
        $firstCommand = new PollTelegramUpdatesCommand(
            $firstClient,
            $firstProcessor,
            $repository,
            $this->clock($now),
            new NullLogger(),
            $this->createMock(SleeperInterface::class),
            432_000,
        );

        self::assertSame(Command::SUCCESS, (new CommandTester($firstCommand))->execute(['--max-cycles' => '1']));
        self::assertSame([null], $firstClient->requestedOffsets);

        $retryClient = new FakeTelegramApiClient([
            [['update_id' => 17]],
            [['update_id' => 18]],
        ]);
        $normal17 = $this->normalCheckpoint(17, 1, $now);
        $retryStore = $this->pollingStore([$recovery, $normal17]);
        $retryStore->expects(self::exactly(2))->method('recordDelivery')->willReturnOnConsecutiveCalls($recovery, $normal17);
        $retryStore->expects(self::once())->method('advance')->willReturn($normal17);
        $retryProcessor = $this->processor(static function (array $payload): TelegramUpdateProcessingResult {
            return (int) $payload['update_id'] === 18
                ? TelegramUpdateProcessingResult::RETRYABLE_FAILURE
                : TelegramUpdateProcessingResult::DUPLICATE;
        });
        $command = new PollTelegramUpdatesCommand(
            $retryClient,
            $retryProcessor,
            $retryStore,
            $this->clock($now),
            new NullLogger(),
            $this->createMock(SleeperInterface::class),
            432_000,
        );

        self::assertSame(Command::SUCCESS, (new CommandTester($command))->execute(['--max-cycles' => '2']));
        self::assertSame([null, 18], $retryClient->requestedOffsets);
    }

    public function testJustUnderQuietPeriodAndIncreasingIdentifiersUseNormalOffsets(): void
    {
        $now = $this->date('2026-12-10 12:00:00');
        $client = new FakeTelegramApiClient([
            [['update_id' => 18]],
            [['update_id' => 19]],
        ]);
        $normal17 = $this->normalCheckpoint(17, 1, $now->modify('-5 days +1 second'));
        $normal18 = $this->normalCheckpoint(18, 2, $now);
        $store = $this->pollingStore([$normal17, $normal18]);
        $store->expects(self::exactly(2))->method('recordDelivery')->willReturnOnConsecutiveCalls($normal17, $normal18);
        $store->expects(self::once())->method('advance')->willReturn($normal18);
        $processor = $this->processor(static function (array $payload): TelegramUpdateProcessingResult {
            return (int) $payload['update_id'] === 19
                ? TelegramUpdateProcessingResult::RETRYABLE_FAILURE
                : TelegramUpdateProcessingResult::PROCESSED;
        });
        $command = $this->command($client, $store, $processor, $this->clock($now));

        self::assertSame(Command::SUCCESS, (new CommandTester($command))->execute(['--max-cycles' => '2']));
        self::assertSame([18, 19], $client->requestedOffsets);
    }

    public function testDoesNotAdvanceOffsetWhileAnotherClaimIsActive(): void
    {
        $now = $this->date('2026-12-10 12:00:00');
        $client = new FakeTelegramApiClient([
            [['update_id' => 17]],
            [['update_id' => 17]],
            [['update_id' => 17]],
            [['update_id' => 17]],
            [['update_id' => 17]],
            [['update_id' => 17]],
            [['update_id' => 17]],
            [['update_id' => 17]],
            [['update_id' => 18]],
        ]);
        $results = [
            TelegramUpdateProcessingResult::IN_PROGRESS,
            TelegramUpdateProcessingResult::IN_PROGRESS,
            TelegramUpdateProcessingResult::IN_PROGRESS,
            TelegramUpdateProcessingResult::IN_PROGRESS,
            TelegramUpdateProcessingResult::IN_PROGRESS,
            TelegramUpdateProcessingResult::IN_PROGRESS,
            TelegramUpdateProcessingResult::IN_PROGRESS,
            TelegramUpdateProcessingResult::PROCESSED,
        ];
        $normal16 = $this->normalCheckpoint(16, 1, $now);
        $normal17 = $this->normalCheckpoint(17, 2, $now);
        $store = $this->pollingStore([
            $normal16,
            $normal16,
            $normal16,
            $normal16,
            $normal16,
            $normal16,
            $normal16,
            $normal16,
            $normal17,
        ]);
        $store->expects(self::exactly(9))
            ->method('recordDelivery')
            ->willReturnOnConsecutiveCalls(
                $normal16,
                $normal16,
                $normal16,
                $normal16,
                $normal16,
                $normal16,
                $normal16,
                $normal16,
                $normal17,
            );
        $store->expects(self::once())->method('advance')->willReturn($normal17);
        $processor = $this->processor(static function (array $payload) use (&$results): TelegramUpdateProcessingResult {
            if ((int) $payload['update_id'] === 18) {
                return TelegramUpdateProcessingResult::RETRYABLE_FAILURE;
            }

            return array_shift($results) ?? throw new RuntimeException('Unexpected repeated update.');
        });
        $delays = [];
        $sleeper = $this->createMock(SleeperInterface::class);
        $sleeper->expects(self::exactly(8))
            ->method('sleep')
            ->willReturnCallback(static function (int $seconds) use (&$delays): void {
                $delays[] = $seconds;
            });
        $command = $this->command($client, $store, $processor, $this->clock($now), $sleeper);

        self::assertSame(Command::SUCCESS, (new CommandTester($command))->execute(['--max-cycles' => '9']));
        self::assertSame([17, 17, 17, 17, 17, 17, 17, 17, 18], $client->requestedOffsets);
        self::assertSame([1, 2, 4, 8, 16, 30, 30, 1], $delays);
    }

    public function testCheckpointReadFailurePausesBeforeCallingTelegram(): void
    {
        $now = $this->date('2026-12-10 12:00:00');
        $state = $this->recoveringCheckpoint(1);
        $store = $this->createMock(TelegramPollingCheckpointStoreInterface::class);
        $read = 0;
        $store->expects(self::exactly(2))
            ->method('getForPolling')
            ->willReturnCallback(static function () use (&$read, $state): TelegramPollingCheckpoint {
                if (++$read === 1) {
                    throw new RuntimeException('Database unavailable.');
                }

                return $state;
            });
        $store->expects(self::once())->method('recordDelivery')->willReturn($state);
        $client = new FakeTelegramApiClient([[['update_id' => 17]]]);
        $processor = $this->createMock(TelegramUpdateProcessor::class);
        $processor->expects(self::once())
            ->method('processPayload')
            ->willReturn(TelegramUpdateProcessingResult::RETRYABLE_FAILURE);

        self::assertSame(Command::SUCCESS, (new CommandTester($this->command($client, $store, $processor, $this->clock($now))))->execute(['--max-cycles' => '2']));
        self::assertSame([null], $client->requestedOffsets);
    }

    public function testReceiptWriteFailureDoesNotRouteUntilTheReceiptIsDurable(): void
    {
        $now = $this->date('2026-12-10 12:00:00');
        $state = $this->recoveringCheckpoint(1);
        $store = $this->pollingStore([$state, $state]);
        $receiptWrite = 0;
        $store->expects(self::exactly(2))
            ->method('recordDelivery')
            ->willReturnCallback(static function () use (&$receiptWrite, $state): TelegramPollingCheckpoint {
                if (++$receiptWrite === 1) {
                    throw new RuntimeException('Database unavailable.');
                }

                return $state;
            });
        $client = new FakeTelegramApiClient([[['update_id' => 17]], [['update_id' => 17]]]);
        $processor = $this->createMock(TelegramUpdateProcessor::class);
        $processor->expects(self::once())
            ->method('processPayload')
            ->willReturn(TelegramUpdateProcessingResult::RETRYABLE_FAILURE);

        self::assertSame(Command::SUCCESS, (new CommandTester($this->command($client, $store, $processor, $this->clock($now))))->execute(['--max-cycles' => '2']));
        self::assertSame([null, null], $client->requestedOffsets);
    }

    public function testFailedCheckpointWriteDoesNotSendANewOffset(): void
    {
        $now = $this->date('2026-12-10 12:00:00');
        $recovering = $this->recoveringCheckpoint(1);
        $normal = $this->normalCheckpoint(17, 1, $now);
        $store = $this->pollingStore([$recovering, $recovering, $normal]);
        $store->expects(self::exactly(3))->method('recordDelivery')->willReturn($recovering);
        $advances = 0;
        $store->expects(self::exactly(2))
            ->method('advance')
            ->willReturnCallback(static function () use (&$advances, $normal): TelegramPollingCheckpoint {
                if (++$advances === 1) {
                    throw new RuntimeException('Database unavailable.');
                }

                return $normal;
            });
        $client = new FakeTelegramApiClient([
            [['update_id' => 17]],
            [['update_id' => 17]],
            [['update_id' => 18]],
        ]);
        $results = [TelegramUpdateProcessingResult::PROCESSED, TelegramUpdateProcessingResult::DUPLICATE];
        $processor = $this->processor(static function (array $payload) use (&$results): TelegramUpdateProcessingResult {
            if ((int) $payload['update_id'] === 18) {
                return TelegramUpdateProcessingResult::RETRYABLE_FAILURE;
            }

            return array_shift($results) ?? throw new RuntimeException('Unexpected repeated update.');
        });

        self::assertSame(Command::SUCCESS, (new CommandTester($this->command($client, $store, $processor, $this->clock($now))))->execute(['--max-cycles' => '3']));
        self::assertSame([null, null, 18], $client->requestedOffsets);
    }

    public function testNoCheckpointProgressKeepsTheSameOffsetAndBacksOff(): void
    {
        $now = $this->date('2026-12-10 12:00:00');
        $checkpoint = $this->normalCheckpoint(16, 5, $now);
        $client = new FakeTelegramApiClient([
            [['update_id' => 17]],
            [['update_id' => 17]],
        ]);
        $store = $this->pollingStore([$checkpoint, $checkpoint]);
        $store->expects(self::exactly(2))->method('recordDelivery')->willReturn($checkpoint);
        $store->expects(self::exactly(2))->method('advance')->willReturn($checkpoint);
        $processor = $this->processor(static fn(array $payload): TelegramUpdateProcessingResult => TelegramUpdateProcessingResult::PROCESSED);
        $delays = [];
        $sleeper = $this->createMock(SleeperInterface::class);
        $sleeper->expects(self::exactly(2))
            ->method('sleep')
            ->willReturnCallback(static function (int $seconds) use (&$delays): void {
                $delays[] = $seconds;
            });
        $command = $this->command($client, $store, $processor, $this->clock($now), $sleeper);

        self::assertSame(Command::SUCCESS, (new CommandTester($command))->execute(['--max-cycles' => '2']));
        self::assertSame([17, 17], $client->requestedOffsets);
        self::assertSame([1, 2], $delays);
    }

    private function command(
        FakeTelegramApiClient $client,
        TelegramPollingCheckpointStoreInterface $store,
        TelegramUpdateProcessor $processor,
        ClockInterface $clock,
        ?SleeperInterface $sleeper = null,
    ): PollTelegramUpdatesCommand {
        return new PollTelegramUpdatesCommand(
            $client,
            $processor,
            $store,
            $clock,
            new NullLogger(),
            $sleeper ?? $this->createMock(SleeperInterface::class),
            432_000,
        );
    }

    /** @param list<TelegramPollingCheckpoint> $checkpoints */
    private function pollingStore(array $checkpoints): MockObject&TelegramPollingCheckpointStoreInterface
    {
        $store = $this->createMock(TelegramPollingCheckpointStoreInterface::class);
        $store->expects(self::exactly(count($checkpoints)))
            ->method('getForPolling')
            ->willReturnOnConsecutiveCalls(...$checkpoints);

        return $store;
    }

    /** @param callable(array<string, mixed>): TelegramUpdateProcessingResult $process */
    private function processor(callable $process): TelegramUpdateProcessor
    {
        $processor = $this->createMock(TelegramUpdateProcessor::class);
        $processor->method('processPayload')->willReturnCallback($process);

        return $processor;
    }

    private function clock(DateTimeImmutable $now): ClockInterface
    {
        $clock = $this->createMock(ClockInterface::class);
        $clock->method('now')->willReturn($now);

        return $clock;
    }

    private function recoveringCheckpoint(int $epoch): TelegramPollingCheckpoint
    {
        return new TelegramPollingCheckpoint(null, 0, null, $epoch, TelegramPollingMode::RECOVERING);
    }

    private function normalCheckpoint(int $updateId, int $sequence, DateTimeImmutable $receivedAt): TelegramPollingCheckpoint
    {
        return new TelegramPollingCheckpoint($updateId, $sequence, $receivedAt, 1, TelegramPollingMode::NORMAL);
    }

    private function date(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date, new DateTimeZone('UTC'));
    }
}
