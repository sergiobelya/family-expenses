<?php

namespace App\Tests\Unit\Presentation\Telegram\Console;

use App\Core\Infrastructure\Persistence\Doctrine\Repository\TelegramUpdateInboxRepository;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Console\PollTelegramUpdatesCommand;
use App\Presentation\Telegram\TelegramUpdateProcessor;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class PollTelegramUpdatesCommandTest extends TestCase
{
    public function testLongPollingDoesNotRequireWebhookSecret(): void
    {
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->once())
            ->method('getUpdates')
            ->with(null, 30)
            ->willReturn([['update_id' => 1]]);

        $updateProcessor = $this->createMock(TelegramUpdateProcessor::class);
        $updateProcessor->expects($this->once())
            ->method('process')
            ->willThrowException(new RuntimeException('Stop after first polled update.'));

        $inboxRepository = $this->createMock(TelegramUpdateInboxRepository::class);
        $inboxRepository->expects($this->once())
            ->method('getNextUpdateOffset')
            ->willReturn(null);

        $command = new PollTelegramUpdatesCommand(
            $telegramClient,
            $updateProcessor,
            $inboxRepository,
            new NullLogger(),
        );

        $commandTester = new CommandTester($command);

        self::assertSame(Command::FAILURE, $commandTester->execute([]));
    }
}
