<?php

namespace App\Tests\Unit\Presentation\Telegram;

use App\Presentation\Telegram\Inbox\TelegramUpdateInboxStoreInterface;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\TelegramUpdateRouter;
use App\Presentation\Telegram\TelegramUpdateProcessor;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class TelegramUpdateProcessorTest extends TestCase
{
    public function testProcessesAndMarksUpdateAsProcessed(): void
    {
        $update = TelegramUpdate::fromArray(['update_id' => 123]);
        $router = $this->createMock(TelegramUpdateRouter::class);
        $router->expects($this->once())->method('route')->with($update);

        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects($this->once())
            ->method('recordIfUnprocessed')
            ->with(123)
            ->willReturn(true);
        $inboxStore->expects($this->once())->method('markProcessed')->with(123);

        $processor = new TelegramUpdateProcessor($router, $inboxStore);

        $this->assertTrue($processor->process($update));
    }

    public function testDoesNotProcessAlreadyProcessedUpdateAgain(): void
    {
        $update = TelegramUpdate::fromArray(['update_id' => 123]);

        $router = $this->createMock(TelegramUpdateRouter::class);
        $router->expects($this->never())->method('route');

        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects($this->once())
            ->method('recordIfUnprocessed')
            ->with(123)
            ->willReturn(false);
        $inboxStore->expects($this->never())->method('markProcessed');

        $processor = new TelegramUpdateProcessor($router, $inboxStore);

        $this->assertFalse($processor->process($update));
    }

    public function testRejectsUpdateWithoutPositiveId(): void
    {
        $processor = new TelegramUpdateProcessor(
            $this->createMock(TelegramUpdateRouter::class),
            $this->createMock(TelegramUpdateInboxStoreInterface::class),
        );

        $this->expectException(InvalidArgumentException::class);
        $processor->process(TelegramUpdate::fromArray([]));
    }
}
