<?php

namespace App\Presentation\Telegram\Console;

use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Inbox\TelegramPollingCheckpoint;
use App\Presentation\Telegram\Inbox\TelegramPollingCheckpointStoreInterface;
use App\Presentation\Telegram\TelegramPollingUpdateResult;
use App\Presentation\Telegram\TelegramUpdateProcessingResult;
use App\Presentation\Telegram\TelegramUpdateProcessor;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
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

    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private TelegramUpdateProcessor $updateProcessor,
        private TelegramPollingCheckpointStoreInterface $checkpointStore,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private int $quietPeriodSeconds,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('Telegram long polling started. Press Ctrl+C to stop.');
        $storageRetryDelay = self::STORAGE_RETRY_DELAY_SECONDS;

        while ($this->pollCycle($storageRetryDelay)) {
        }

        return Command::FAILURE;
    }

    private function pollCycle(int &$storageRetryDelay): bool
    {
        $checkpoint = $this->readCheckpoint($storageRetryDelay);
        if ($checkpoint === null) {
            return true;
        }

        $offset = $checkpoint->offset();
        $updates = $this->fetchUpdates($offset);
        if ($updates === null) {
            return true;
        }
        if ($updates === []) {
            $storageRetryDelay = self::STORAGE_RETRY_DELAY_SECONDS;

            return true;
        }

        return $this->processBatch($updates, $offset, $storageRetryDelay);
    }

    private function readCheckpoint(int &$storageRetryDelay): ?TelegramPollingCheckpoint
    {
        try {
            $checkpoint = $this->checkpointStore->getForPolling($this->clock->now(), $this->quietPeriodSeconds);
            $this->logRecovery($checkpoint);

            return $checkpoint;
        } catch (Throwable $e) {
            $this->logger->error('Could not read or update the Telegram polling checkpoint; polling paused', [
                'error' => $e->getMessage(),
            ]);
            $this->pauseAfterStorageFailure($storageRetryDelay);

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
            sleep(1);

            return null;
        }
    }

    /** @param list<array<string, mixed>> $updates */
    private function processBatch(array $updates, ?int $offset, int &$storageRetryDelay): bool
    {
        $receivedAt = $this->clock->now();
        foreach ($updates as $data) {
            $result = $this->processUpdate($data, $receivedAt, $offset);
            if ($result === TelegramPollingUpdateResult::FAILED) {
                return false;
            }
            if ($result === TelegramPollingUpdateResult::STORAGE_UNAVAILABLE) {
                $this->pauseAfterStorageFailure($storageRetryDelay);

                return true;
            }
            if ($result === TelegramPollingUpdateResult::IN_PROGRESS) {
                sleep(self::STORAGE_RETRY_DELAY_SECONDS);

                return true;
            }

            $storageRetryDelay = self::STORAGE_RETRY_DELAY_SECONDS;
        }

        return true;
    }

    /** @param array<string, mixed> $data */
    private function processUpdate(array $data, DateTimeImmutable $receivedAt, ?int $offset): TelegramPollingUpdateResult
    {
        $updateId = $this->extractUpdateId($data, $offset);
        if ($updateId === null) {
            return TelegramPollingUpdateResult::FAILED;
        }
        if (!$this->recordDelivery($updateId, $receivedAt)) {
            return TelegramPollingUpdateResult::STORAGE_UNAVAILABLE;
        }

        $update = $this->parseUpdate($data, $offset);
        if ($update === null) {
            return TelegramPollingUpdateResult::FAILED;
        }

        $result = $this->runProcessor($update, $offset);
        if ($result === null) {
            return TelegramPollingUpdateResult::FAILED;
        }
        if ($result === TelegramUpdateProcessingResult::IN_PROGRESS) {
            return TelegramPollingUpdateResult::IN_PROGRESS;
        }
        if (!$this->advanceCheckpoint($update->updateId)) {
            return TelegramPollingUpdateResult::STORAGE_UNAVAILABLE;
        }

        return TelegramPollingUpdateResult::PROCESSED;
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

    /** @param array<string, mixed> $data */
    private function parseUpdate(array $data, ?int $offset): ?TelegramUpdate
    {
        try {
            return TelegramUpdate::fromArray($data);
        } catch (Throwable $e) {
            $this->logger->error('Failed to parse Telegram update; polling stopped without advancing its offset', [
                'offset' => $offset,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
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

    private function runProcessor(TelegramUpdate $update, ?int $offset): ?TelegramUpdateProcessingResult
    {
        try {
            return $this->updateProcessor->process($update);
        } catch (Throwable $e) {
            $this->logger->error('Failed to process Telegram update; polling stopped without advancing its offset', [
                'offset' => $offset,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function advanceCheckpoint(int $updateId): bool
    {
        try {
            $this->logRecovery($this->checkpointStore->advance());

            return true;
        } catch (Throwable $e) {
            $this->logger->error('Could not advance the Telegram polling checkpoint; polling paused', [
                'update_id' => $updateId,
                'error' => $e->getMessage(),
            ]);

            return false;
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

    private function pauseAfterStorageFailure(int &$retryDelay): void
    {
        sleep($retryDelay);
        $retryDelay = min($retryDelay * 2, 30);
    }
}
