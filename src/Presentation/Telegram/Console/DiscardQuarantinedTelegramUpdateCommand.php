<?php

namespace App\Presentation\Telegram\Console;

use App\Presentation\Telegram\Inbox\TelegramUpdateInboxStoreInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:telegram:quarantine:discard')]
final class DiscardQuarantinedTelegramUpdateCommand extends Command
{
    public function __construct(private readonly TelegramUpdateInboxStoreInterface $inboxStore)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addArgument('update-id', InputArgument::REQUIRED, 'Quarantined Telegram update ID');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $updateId = filter_var($input->getArgument('update-id'), FILTER_VALIDATE_INT);
        if ($updateId === false || $updateId < 1) {
            $output->writeln('<error>Telegram update ID must be a positive integer.</error>');

            return Command::FAILURE;
        }

        if (!$this->inboxStore->discardQuarantinedPayload($updateId)) {
            $output->writeln(sprintf(
                '<error>No replay payload is available for quarantined Telegram update %d.</error>',
                $updateId,
            ));

            return Command::FAILURE;
        }

        $output->writeln(sprintf('Discarded replay payload for Telegram update %d.', $updateId));

        return Command::SUCCESS;
    }
}
