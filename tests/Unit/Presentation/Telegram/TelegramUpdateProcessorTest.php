<?php

namespace App\Tests\Unit\Presentation\Telegram;

use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\TelegramUpdateRouter;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxStoreInterface;
use App\Presentation\Telegram\TelegramUpdateProcessor;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TelegramUpdateProcessorTest extends TestCase
{
    public function testProcessesAndMarksUpdateAsProcessed(): void
    {
        $update = TelegramUpdate::fromArray([
            'update_id' => 123,
            'message' => [
                'message_id' => 1,
                'chat' => ['id' => 111, 'type' => 'private'],
                'from' => ['id' => 222],
                'text' => '/start',
            ],
        ]);
        $router = $this->createMock(TelegramUpdateRouter::class);
        $router->expects($this->once())->method('route')->with($update);

        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects($this->once())
            ->method('recordIfUnprocessed')
            ->with(123)
            ->willReturn(true);
        $inboxStore->expects($this->once())->method('markProcessed')->with(123);

        $processor = new TelegramUpdateProcessor(
            $router,
            $inboxStore,
            $this->createMock(TelegramApiClientInterface::class),
        );

        $this->assertTrue($processor->process($update));
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('nonPrivateMessageUpdates')]
    public function testDoesNotRouteNonPrivateMessageAndMarksItAsProcessed(array $payload, string $chatType): void
    {
        $update = TelegramUpdate::fromArray($payload);
        self::assertSame($chatType, $update->chatType);
        $router = $this->createMock(TelegramUpdateRouter::class);
        $router->expects($this->never())->method('route');

        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->never())->method('answerCallbackQuery');
        $telegramClient->expects($this->never())->method('sendMessage');

        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects($this->once())
            ->method('recordIfUnprocessed')
            ->with($update->updateId)
            ->willReturn(true);
        $inboxStore->expects($this->once())->method('markProcessed')->with($update->updateId);

        $processor = new TelegramUpdateProcessor($router, $inboxStore, $telegramClient);

        self::assertTrue($processor->process($update));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function nonPrivateMessageUpdates(): iterable
    {
        foreach (['group', 'supergroup'] as $index => $chatType) {
            yield $chatType => [[
                'update_id' => 130 + $index,
                'message' => [
                    'message_id' => 1,
                    'chat' => ['id' => -100, 'type' => $chatType],
                    'from' => ['id' => 222],
                    'text' => '/start',
                ],
            ], $chatType];
        }

        yield 'channel post' => [[
            'update_id' => 132,
            'channel_post' => [
                'message_id' => 1,
                'chat' => ['id' => -100, 'type' => 'channel'],
                'text' => '/start',
            ],
        ], 'channel'];
    }

    public function testRejectsNonPrivateCallbackAndAnswersWithoutSendingMessage(): void
    {
        $update = TelegramUpdate::fromArray([
            'update_id' => 133,
            'callback_query' => [
                'id' => 'callback-group',
                'from' => ['id' => 222],
                'data' => 'menu',
                'message' => [
                    'message_id' => 1,
                    'chat' => ['id' => -100, 'type' => 'group'],
                ],
            ],
        ]);
        self::assertSame('group', $update->chatType);
        $router = $this->createMock(TelegramUpdateRouter::class);
        $router->expects($this->never())->method('route');

        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->once())
            ->method('answerCallbackQuery')
            ->with('callback-group', null, false)
            ->willReturn(true);
        $telegramClient->expects($this->never())->method('sendMessage');

        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects($this->once())->method('recordIfUnprocessed')->with(133)->willReturn(true);
        $inboxStore->expects($this->once())->method('markProcessed')->with(133);

        $processor = new TelegramUpdateProcessor($router, $inboxStore, $telegramClient);

        self::assertTrue($processor->process($update));
    }

    public function testProcessesPrivateCallbackQuery(): void
    {
        $update = TelegramUpdate::fromArray([
            'update_id' => 134,
            'callback_query' => [
                'id' => 'callback-private',
                'from' => ['id' => 222],
                'data' => 'menu',
                'message' => [
                    'message_id' => 1,
                    'chat' => ['id' => 111, 'type' => 'private'],
                ],
            ],
        ]);
        self::assertSame('private', $update->chatType);
        self::assertSame('private', $update->withText('Converted menu action')->chatType);
        $router = $this->createMock(TelegramUpdateRouter::class);
        $router->expects($this->once())->method('route')->with($update);

        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->never())->method('answerCallbackQuery');

        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects($this->once())->method('recordIfUnprocessed')->with(134)->willReturn(true);
        $inboxStore->expects($this->once())->method('markProcessed')->with(134);

        $processor = new TelegramUpdateProcessor($router, $inboxStore, $telegramClient);

        self::assertTrue($processor->process($update));
    }

    public function testRejectsCallbackWithoutPrivateChatAndAnswersIt(): void
    {
        $update = TelegramUpdate::fromArray([
            'update_id' => 135,
            'callback_query' => [
                'id' => 'inline-callback',
                'from' => ['id' => 222],
                'data' => 'menu',
                'inline_message_id' => 'inline-message',
            ],
        ]);
        $router = $this->createMock(TelegramUpdateRouter::class);
        $router->expects($this->never())->method('route');

        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->once())
            ->method('answerCallbackQuery')
            ->with('inline-callback', null, false)
            ->willReturn(true);
        $telegramClient->expects($this->never())->method('sendMessage');

        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects($this->once())->method('recordIfUnprocessed')->with(135)->willReturn(true);
        $inboxStore->expects($this->once())->method('markProcessed')->with(135);

        $processor = new TelegramUpdateProcessor($router, $inboxStore, $telegramClient);

        self::assertNull($update->chatType);
        self::assertTrue($processor->process($update));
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

        $processor = new TelegramUpdateProcessor($router, $inboxStore, $this->createMock(TelegramApiClientInterface::class));

        $this->assertFalse($processor->process($update));
    }

    public function testRejectsUpdateWithoutPositiveId(): void
    {
        $processor = new TelegramUpdateProcessor(
            $this->createMock(TelegramUpdateRouter::class),
            $this->createMock(TelegramUpdateInboxStoreInterface::class),
            $this->createMock(TelegramApiClientInterface::class),
        );

        $this->expectException(InvalidArgumentException::class);
        $processor->process(TelegramUpdate::fromArray([]));
    }
}
