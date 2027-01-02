<?php

namespace App\Presentation\Telegram\Console;

use App\Presentation\Telegram\Inbox\TelegramPollingCheckpointStoreInterface;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:telegram:retention:cleanup',
    description: 'Purge completed Telegram update inbox records and receipts',
)]
final class TelegramRetentionCleanupCommand extends Command
{
    public function __construct(
        private TelegramPollingCheckpointStoreInterface $checkpointStore,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private int $retentionDays,
        private int $quarantineRetentionDays,
    ) {
        if ($this->retentionDays < 1 || $this->quarantineRetentionDays < 1) {
            throw new InvalidArgumentException('Telegram update inbox retention must be positive.');
        }

        parent::__construct();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $now = $this->clock->now();
        $completedBefore = $now->modify(sprintf('-%d days', $this->retentionDays));
        $quarantinedBefore = $now->modify(sprintf('-%d days', $this->quarantineRetentionDays));
        $result = $this->checkpointStore->purgeCompletedBefore($completedBefore, $quarantinedBefore);
        $context = [
            'inbox_rows_deleted' => $result->inboxRowsDeleted,
            'receipts_deleted' => $result->receiptsDeleted,
            'quarantined_rows_deleted' => $result->quarantinedRowsDeleted,
            'replay_payloads_deleted' => $result->replayPayloadsDeleted,
        ];
        $this->logger->info('Telegram update retention cleanup completed', $context);
        $output->writeln(sprintf(
            'Deleted %d completed inbox rows (%d quarantined), %d replay payloads and %d receipts.',
            $result->inboxRowsDeleted,
            $result->quarantinedRowsDeleted,
            $result->replayPayloadsDeleted,
            $result->receiptsDeleted,
        ));

        return Command::SUCCESS;
    }
}
