<?php

namespace App\Presentation\Telegram\Console;

use App\Presentation\Telegram\TelegramUpdateProcessingResult;
use App\Presentation\Telegram\TelegramUpdateProcessor;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'app:telegram:quarantine:replay')]
final class ReplayQuarantinedTelegramUpdateCommand extends Command
{
    public function __construct(
        private readonly TelegramUpdateProcessor $updateProcessor,
        private readonly LoggerInterface $logger,
    ) {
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

        try {
            $result = $this->updateProcessor->replayQuarantined($updateId);
        } catch (Throwable $exception) {
            $this->logger->error('Could not replay a quarantined Telegram update', [
                'update_id' => $updateId,
                'exception_class' => $exception::class,
            ]);
            $output->writeln(sprintf('<error>Could not replay Telegram update %d.</error>', $updateId));

            return Command::FAILURE;
        }

        if ($result === null) {
            $output->writeln(sprintf(
                '<error>No unexpired replay payload is available for Telegram update %d.</error>',
                $updateId,
            ));

            return Command::FAILURE;
        }

        if (in_array($result, [TelegramUpdateProcessingResult::PROCESSED, TelegramUpdateProcessingResult::DUPLICATE], true)) {
            $output->writeln(sprintf('Replay completed for Telegram update %d.', $updateId));

            return Command::SUCCESS;
        }

        $output->writeln(sprintf(
            '<error>Replay did not complete for Telegram update %d; inspect its quarantine status.</error>',
            $updateId,
        ));

        return Command::FAILURE;
    }
}
