<?php

namespace App\Presentation\Telegram\Console;

use App\Presentation\Telegram\Inbox\TelegramQuarantinedUpdate;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxStoreInterface;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:telegram:quarantine:list',
    description: 'List quarantined Telegram updates without displaying payloads',
)]
final class ListQuarantinedTelegramUpdatesCommand extends Command
{
    public function __construct(private TelegramUpdateInboxStoreInterface $inboxStore)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of entries to list', '50');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = filter_var($input->getOption('limit'), FILTER_VALIDATE_INT);
        if (!is_int($limit) || $limit < 1 || $limit > 500) {
            throw new InvalidArgumentException('The list limit must be between 1 and 500.');
        }

        $io = new SymfonyStyle($input, $output);
        $quarantined = $this->inboxStore->findQuarantined($limit);
        if ($quarantined === []) {
            $io->success('No quarantined Telegram updates.');

            return Command::SUCCESS;
        }

        $io->table(
            ['Update ID', 'Attempts', 'Failure', 'Failure detail', 'First failure (UTC)', 'Last failure (UTC)', 'Quarantined (UTC)'],
            array_map($this->row(...), $quarantined),
        );

        return Command::SUCCESS;
    }

    /** @return array{int, int, string, string, string, string, string} */
    private function row(TelegramQuarantinedUpdate $update): array
    {
        return [
            $update->updateId,
            $update->attemptCount,
            $update->failureClass === null ? 'unknown' : $update->failureClass->value,
            $update->sanitizedError ?? '-',
            $update->firstFailureAt?->format(DATE_ATOM) ?? '-',
            $update->lastFailureAt?->format(DATE_ATOM) ?? '-',
            $update->quarantinedAt->format(DATE_ATOM),
        ];
    }
}
