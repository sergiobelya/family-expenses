<?php

namespace App\Tests\Unit\Presentation\Telegram\Console;

use App\Presentation\Telegram\Console\DiscardQuarantinedTelegramUpdateCommand;
use App\Presentation\Telegram\Console\ReplayQuarantinedTelegramUpdateCommand;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxStoreInterface;
use App\Presentation\Telegram\TelegramUpdateProcessingResult;
use App\Presentation\Telegram\TelegramUpdateProcessor;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class QuarantinedTelegramUpdateCommandsTest extends TestCase
{
    public function testReplayCommandShowsOnlyAStatusAndUsesTheRequestedUpdateId(): void
    {
        $processor = $this->createMock(TelegramUpdateProcessor::class);
        $processor->expects(self::once())
            ->method('replayQuarantined')
            ->with(123)
            ->willReturn(TelegramUpdateProcessingResult::PROCESSED);
        $command = new ReplayQuarantinedTelegramUpdateCommand($processor, new NullLogger());
        $tester = new CommandTester($command);

        self::assertSame(Command::SUCCESS, $tester->execute(['update-id' => '123']));
        self::assertSame('Replay completed for Telegram update 123.', trim($tester->getDisplay()));
        self::assertStringNotContainsString('secret', $tester->getDisplay());
    }

    public function testReplayCommandRejectsUnavailablePayloadWithoutExposingContent(): void
    {
        $processor = $this->createMock(TelegramUpdateProcessor::class);
        $processor->expects(self::once())->method('replayQuarantined')->with(123)->willReturn(null);
        $command = new ReplayQuarantinedTelegramUpdateCommand($processor, new NullLogger());
        $tester = new CommandTester($command);

        self::assertSame(Command::FAILURE, $tester->execute(['update-id' => '123']));
        self::assertStringContainsString('No unexpired replay payload is available', $tester->getDisplay());
        self::assertStringNotContainsString('secret', $tester->getDisplay());
    }

    public function testDiscardCommandClearsPayloadWithoutDisplayingIt(): void
    {
        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects(self::once())->method('discardQuarantinedPayload')->with(123)->willReturn(true);
        $command = new DiscardQuarantinedTelegramUpdateCommand($inboxStore);
        $tester = new CommandTester($command);

        self::assertSame(Command::SUCCESS, $tester->execute(['update-id' => '123']));
        self::assertSame('Discarded replay payload for Telegram update 123.', trim($tester->getDisplay()));
        self::assertStringNotContainsString('secret', $tester->getDisplay());
    }
}
