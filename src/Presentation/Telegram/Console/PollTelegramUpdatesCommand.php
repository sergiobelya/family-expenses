<?php

namespace App\Presentation\Telegram\Console;

use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Console\Sleeper\SleeperInterface;
use App\Presentation\Telegram\Inbox\TelegramPollingCheckpoint;
use App\Presentation\Telegram\Inbox\TelegramPollingCheckpointStoreInterface;
use App\Presentation\Telegram\TelegramPollingUpdateResult;
use App\Presentation\Telegram\TelegramUpdateProcessingResult;
use App\Presentation\Telegram\TelegramUpdateProcessor;
use DateTimeImmutable;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(
    name: 'app:telegram:poll',
    description: 'Receive and process Telegram updates using long polling',
)]
final class PollTelegramUpdatesCommand extends Command
{
    private const int LONG_POLL_TIMEOUT = 30;
    private const int STORAGE_RETRY_DELAY_SECONDS = 1;
    private const int MAX_RETRY_DELAY_SECONDS = 30;

    private int $storageRetryDelay = self::STORAGE_RETRY_DELAY_SECONDS;
    private int $noProgressRetryDelay = self::STORAGE_RETRY_DELAY_SECONDS;

    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private TelegramUpdateProcessor $updateProcessor,
        private TelegramPollingCheckpointStoreInterface $checkpointStore,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private SleeperInterface $sleeper,
        private int $quietPeriodSeconds,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $maxCycles = filter_var($input->getOption('max-cycles'), FILTER_VALIDATE_INT);
        if (!is_int($maxCycles) || $maxCycles < 0) {
            throw new InvalidArgumentException('The maximum polling cycle count must be a non-negative integer.');
        }

        $output->writeln('Telegram long polling started. Press Ctrl+C to stop.');
        $this->storageRetryDelay = self::STORAGE_RETRY_DELAY_SECONDS;
        $this->noProgressRetryDelay = self::STORAGE_RETRY_DELAY_SECONDS;
        $cycles = 0;

        while (true) {
            if (!$this->pollCycle()) {
                return Command::FAILURE;
            }

            $cycles++;
            if ($maxCycles > 0 && $cycles >= $maxCycles) {
                return Command::SUCCESS;
            }
        }
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addOption('max-cycles', null, InputOption::VALUE_REQUIRED, 'Stop after this many polling cycles; 0 means unlimited', '0');
    }

    private function pollCycle(): bool
    {
        $checkpoint = $this->readCheckpoint();
        if ($checkpoint === null) {
            return true;
        }

        $offset = $checkpoint->offset();
        $updates = $this->fetchUpdates($offset);
        if ($updates === null) {
            return true;
        }
        if ($updates === []) {
            $this->storageRetryDelay = self::STORAGE_RETRY_DELAY_SECONDS;
            $this->noProgressRetryDelay = self::STORAGE_RETRY_DELAY_SECONDS;

            return true;
        }

        return $this->processBatch($updates, $checkpoint);
    }

    private function readCheckpoint(): ?TelegramPollingCheckpoint
    {
        try {
            $checkpoint = $this->checkpointStore->getForPolling($this->clock->now(), $this->quietPeriodSeconds);
            $this->logRecovery($checkpoint);

            return $checkpoint;
        } catch (Throwable $e) {
            $this->logger->error('Could not read or update the Telegram polling checkpoint; polling paused', [
                'error' => $e->getMessage(),
            ]);
            $this->pauseAfterStorageFailure();

            return null;
        }
    }

    /** @return list<array<string, mixed>>|null */
    private function fetchUpdates(?int $offset): ?array
    {
        try {
            return $this->telegramClient->getUpdates($offset, self::LONG_POLL_TIMEOUT);
        } catch (Throwable $e) {
            $this->logger->error('Telegram getUpdates failed; retrying without advancing the offset', [
                'offset' => $offset,
                'error' => $e->getMessage(),
            ]);
            $this->sleeper->sleep(self::STORAGE_RETRY_DELAY_SECONDS);

            return null;
        }
    }

    /** @param list<array<string, mixed>> $updates */
    private function processBatch(
        array $updates,
        TelegramPollingCheckpoint $checkpoint,
    ): bool {
        $receivedAt = $this->clock->now();
        $offset = $checkpoint->offset();
        $checkpointReceiptSequence = $checkpoint->checkpointReceiptSequence;
        foreach ($updates as $data) {
            $result = $this->processUpdate($data, $receivedAt, $offset, $checkpointReceiptSequence);
            if ($result === TelegramPollingUpdateResult::FAILED) {
                return false;
            }
            if ($result === TelegramPollingUpdateResult::STORAGE_UNAVAILABLE) {
                $this->pauseAfterStorageFailure();

                return true;
            }
            if ($result === TelegramPollingUpdateResult::IN_PROGRESS) {
                $this->logger->warning('Telegram update is still claimed; polling paused without advancing its offset', [
                    'update_id' => $data['update_id'] ?? null,
                    'offset' => $offset,
                ]);
                $this->pauseAfterNoProgress();

                return true;
            }
            if ($result === TelegramPollingUpdateResult::RETRYABLE_FAILURE) {
                $this->sleeper->sleep(self::STORAGE_RETRY_DELAY_SECONDS);

                return true;
            }
            if ($result === TelegramPollingUpdateResult::NO_PROGRESS) {
                $this->logger->warning('Telegram polling checkpoint did not advance; polling paused', [
                    'checkpoint_receipt_sequence' => $checkpointReceiptSequence,
                ]);
                $this->pauseAfterNoProgress();

                return true;
            }

            $this->storageRetryDelay = self::STORAGE_RETRY_DELAY_SECONDS;
            $this->noProgressRetryDelay = self::STORAGE_RETRY_DELAY_SECONDS;
        }

        return true;
    }

    /** @param array<string, mixed> $data */
    private function processUpdate(
        array $data,
        DateTimeImmutable $receivedAt,
        ?int $offset,
        int &$checkpointReceiptSequence,
    ): TelegramPollingUpdateResult {
        $updateId = $this->extractUpdateId($data, $offset);
        if ($updateId === null) {
            return TelegramPollingUpdateResult::FAILED;
        }
        if (!$this->recordDelivery($updateId, $receivedAt)) {
            return TelegramPollingUpdateResult::STORAGE_UNAVAILABLE;
        }

        $result = $this->runProcessor($data, $offset);
        if ($result === TelegramPollingUpdateResult::STORAGE_UNAVAILABLE) {
            return TelegramPollingUpdateResult::STORAGE_UNAVAILABLE;
        }
        if ($result === TelegramUpdateProcessingResult::IN_PROGRESS) {
            return TelegramPollingUpdateResult::IN_PROGRESS;
        }
        if ($result === TelegramUpdateProcessingResult::RETRYABLE_FAILURE) {
            return TelegramPollingUpdateResult::RETRYABLE_FAILURE;
        }

        if (!in_array($result, [
            TelegramUpdateProcessingResult::PROCESSED,
            TelegramUpdateProcessingResult::DUPLICATE,
            TelegramUpdateProcessingResult::QUARANTINED,
        ], true)) {
            return TelegramPollingUpdateResult::FAILED;
        }

        return $this->advanceCheckpoint($updateId, $checkpointReceiptSequence);
    }

    /** @param array<string, mixed> $data */
    private function extractUpdateId(array $data, ?int $offset): ?int
    {
        $updateId = $data['update_id'] ?? null;
        if (is_int($updateId) && $updateId > 0) {
            return $updateId;
        }
        if (is_string($updateId) && ctype_digit($updateId)) {
            $parsed = filter_var($updateId, FILTER_VALIDATE_INT);
            if ($parsed !== false && $parsed > 0) {
                return $parsed;
            }
        }

        $this->logger->error('Telegram update has no valid update_id; polling stopped without advancing its offset', [
            'offset' => $offset,
        ]);

        return null;
    }


    private function recordDelivery(int $updateId, DateTimeImmutable $receivedAt): bool
    {
        try {
            $this->logRecovery($this->checkpointStore->recordDelivery(
                $updateId,
                $receivedAt,
                $this->quietPeriodSeconds,
            ));

            return true;
        } catch (Throwable $e) {
            $this->logger->error('Could not durably record a Telegram update receipt; polling paused', [
                'update_id' => $updateId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function runProcessor(array $payload, ?int $offset): TelegramUpdateProcessingResult|TelegramPollingUpdateResult
    {
        try {
            return $this->updateProcessor->processPayload($payload);
        } catch (Throwable $e) {
            $this->logger->error('Could not durably process a Telegram update; polling paused without advancing its offset', [
                'offset' => $offset,
                'error' => $e->getMessage(),
            ]);

            return TelegramPollingUpdateResult::STORAGE_UNAVAILABLE;
        }
    }

    private function advanceCheckpoint(int $updateId, int &$previousReceiptSequence): TelegramPollingUpdateResult
    {
        try {
            $checkpoint = $this->checkpointStore->advance();
            $this->logRecovery($checkpoint);

            if ($checkpoint->checkpointReceiptSequence <= $previousReceiptSequence) {
                return TelegramPollingUpdateResult::NO_PROGRESS;
            }

            $previousReceiptSequence = $checkpoint->checkpointReceiptSequence;

            return TelegramPollingUpdateResult::PROCESSED;
        } catch (Throwable $e) {
            $this->logger->error('Could not advance the Telegram polling checkpoint; polling paused', [
                'update_id' => $updateId,
                'error' => $e->getMessage(),
            ]);

            return TelegramPollingUpdateResult::STORAGE_UNAVAILABLE;
        }
    }

    private function logRecovery(TelegramPollingCheckpoint $checkpoint): void
    {
        if (!$checkpoint->recoveryStarted) {
            return;
        }

        $this->logger->warning('Telegram polling entered offsetless recovery', [
            'previous_checkpoint_update_id' => $checkpoint->previousCheckpointUpdateId,
            'epoch' => $checkpoint->epoch,
        ]);
    }

    private function pauseAfterStorageFailure(): void
    {
        $this->sleeper->sleep($this->storageRetryDelay);
        $this->storageRetryDelay = min($this->storageRetryDelay * 2, self::MAX_RETRY_DELAY_SECONDS);
    }

    private function pauseAfterNoProgress(): void
    {
        $this->sleeper->sleep($this->noProgressRetryDelay);
        $this->noProgressRetryDelay = min($this->noProgressRetryDelay * 2, self::MAX_RETRY_DELAY_SECONDS);
    }
}
