<?php

namespace App\Presentation\Telegram\Console;

use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxStoreInterface;
use App\Presentation\Telegram\TelegramPollingState;
use App\Presentation\Telegram\TelegramUpdateProcessor;
use App\Presentation\Telegram\TelegramUpdateProcessingResult;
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

    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private TelegramUpdateProcessor $updateProcessor,
        private TelegramUpdateInboxStoreInterface $inboxStore,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $latestUpdate = $this->inboxStore->getLatestReceivedUpdate();
        $initialOffset = $latestUpdate === null
            ? null
            : $latestUpdate->updateId + ($latestUpdate->processedAt === null ? 0 : 1);
        $pollingState = new TelegramPollingState($initialOffset, $latestUpdate?->receivedAt);
        $output->writeln('Telegram long polling started. Press Ctrl+C to stop.');

        while (true) {
            $offset = $pollingState->nextOffset($this->clock->now());

            try {
                $updates = $this->telegramClient->getUpdates($offset, self::LONG_POLL_TIMEOUT);
            } catch (Throwable $e) {
                $this->logger->error('Telegram getUpdates failed; retrying without advancing the offset', [
                    'offset' => $offset,
                    'error' => $e->getMessage(),
                ]);
                sleep(1);
                continue;
            }

            $receivedAt = $this->clock->now();
            $updateInProgress = false;
            foreach ($updates as $data) {
                try {
                    $update = TelegramUpdate::fromArray($data);
                    $result = $this->updateProcessor->process($update);
                    if ($result === TelegramUpdateProcessingResult::IN_PROGRESS) {
                        $updateInProgress = true;
                        break;
                    }

                    $pollingState->markProcessed($update->updateId, $receivedAt);
                } catch (Throwable $e) {
                    $this->logger->error('Failed to process Telegram update; polling stopped without advancing its offset', [
                        'offset' => $offset,
                        'error' => $e->getMessage(),
                    ]);

                    return Command::FAILURE;
                }
            }

            if ($updateInProgress) {
                sleep(1);
            }
        }
    }
}
