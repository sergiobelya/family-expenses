<?php

namespace App\Tests\Unit\Presentation\Telegram;

use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\TelegramUpdateRouter;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxClaim;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxClaimResult;
use App\Presentation\Telegram\Inbox\TelegramUpdateFailureClass;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxFailureResult;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxReplayClaim;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxStoreInterface;
use App\Presentation\Telegram\Inbox\TelegramChatFenceCoordinatorInterface;
use App\Presentation\Telegram\Inbox\TelegramChatFenceLease;
use App\Presentation\Telegram\TelegramUpdateProcessingResult;
use App\Presentation\Telegram\TelegramUpdateProcessor;
use App\Core\Application\Messenger\CommandFence;
use App\Core\Application\Messenger\CommandFenceRejectedException;
use App\Tests\Fixtures\InMemoryTelegramChatFenceCoordinator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class TelegramUpdateProcessorTest extends TestCase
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
        $claim = new TelegramUpdateInboxClaim(123, 'owner-token');
        $router = $this->createMock(TelegramUpdateRouter::class);
        $router->expects($this->once())->method('route')->with($update);

        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects($this->once())
            ->method('claim')
            ->with(123)
            ->willReturn(TelegramUpdateInboxClaimResult::claimed($claim));
        $inboxStore->expects($this->once())->method('markProcessed')->with($claim)->willReturn(true);
        $inboxStore->expects($this->once())->method('release')->with($claim);

        $processor = $this->createProcessor($router, $inboxStore, $this->createMock(TelegramApiClientInterface::class));

        self::assertSame(TelegramUpdateProcessingResult::PROCESSED, $processor->process($update));
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('nonPrivateMessageUpdates')]
    public function testDoesNotRouteNonPrivateMessageAndMarksItAsProcessed(array $payload, string $chatType): void
    {
        $update = TelegramUpdate::fromArray($payload);
        self::assertSame($chatType, $update->chatType);
        $claim = new TelegramUpdateInboxClaim($update->updateId, 'owner-token');
        $router = $this->createMock(TelegramUpdateRouter::class);
        $router->expects($this->never())->method('route');

        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->never())->method('answerCallbackQuery');
        $telegramClient->expects($this->never())->method('sendMessage');

        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects($this->once())
            ->method('claim')
            ->with($update->updateId)
            ->willReturn(TelegramUpdateInboxClaimResult::claimed($claim));
        $inboxStore->expects($this->once())->method('markProcessed')->with($claim)->willReturn(true);
        $inboxStore->expects($this->once())->method('release')->with($claim);

        $processor = $this->createProcessor($router, $inboxStore, $telegramClient);

        self::assertSame(TelegramUpdateProcessingResult::PROCESSED, $processor->process($update));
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
        $claim = new TelegramUpdateInboxClaim(133, 'owner-token');
        $router = $this->createMock(TelegramUpdateRouter::class);
        $router->expects($this->never())->method('route');

        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->once())
            ->method('answerCallbackQuery')
            ->with('callback-group', null, false)
            ->willReturn(true);
        $telegramClient->expects($this->never())->method('sendMessage');

        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects($this->once())
            ->method('claim')
            ->with(133)
            ->willReturn(TelegramUpdateInboxClaimResult::claimed($claim));
        $inboxStore->expects($this->once())->method('markProcessed')->with($claim)->willReturn(true);
        $inboxStore->expects($this->once())->method('release')->with($claim);

        $processor = $this->createProcessor($router, $inboxStore, $telegramClient);

        self::assertSame(TelegramUpdateProcessingResult::PROCESSED, $processor->process($update));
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
        $claim = new TelegramUpdateInboxClaim(134, 'owner-token');
        $router = $this->createMock(TelegramUpdateRouter::class);
        $router->expects($this->once())->method('route')->with($update);

        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->never())->method('answerCallbackQuery');

        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects($this->once())
            ->method('claim')
            ->with(134)
            ->willReturn(TelegramUpdateInboxClaimResult::claimed($claim));
        $inboxStore->expects($this->once())->method('markProcessed')->with($claim)->willReturn(true);
        $inboxStore->expects($this->once())->method('release')->with($claim);

        $processor = $this->createProcessor($router, $inboxStore, $telegramClient);

        self::assertSame(TelegramUpdateProcessingResult::PROCESSED, $processor->process($update));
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
        $claim = new TelegramUpdateInboxClaim(135, 'owner-token');
        $router = $this->createMock(TelegramUpdateRouter::class);
        $router->expects($this->never())->method('route');

        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects($this->once())
            ->method('answerCallbackQuery')
            ->with('inline-callback', null, false)
            ->willReturn(true);
        $telegramClient->expects($this->never())->method('sendMessage');

        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects($this->once())
            ->method('claim')
            ->with(135)
            ->willReturn(TelegramUpdateInboxClaimResult::claimed($claim));
        $inboxStore->expects($this->once())->method('markProcessed')->with($claim)->willReturn(true);
        $inboxStore->expects($this->once())->method('release')->with($claim);

        $processor = $this->createProcessor($router, $inboxStore, $telegramClient);

        self::assertNull($update->chatType);
        self::assertSame(TelegramUpdateProcessingResult::PROCESSED, $processor->process($update));
    }

    public function testDoesNotProcessAlreadyProcessedUpdateAgain(): void
    {
        $update = TelegramUpdate::fromArray(['update_id' => 123]);

        $router = $this->createMock(TelegramUpdateRouter::class);
        $router->expects($this->never())->method('route');

        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects($this->once())
            ->method('claim')
            ->with(123)
            ->willReturn(TelegramUpdateInboxClaimResult::processed());
        $inboxStore->expects($this->never())->method('markProcessed');
        $inboxStore->expects($this->never())->method('release');

        $processor = $this->createProcessor($router, $inboxStore, $this->createMock(TelegramApiClientInterface::class));

        self::assertSame(TelegramUpdateProcessingResult::DUPLICATE, $processor->process($update));
    }

    public function testDoesNotRouteAnUpdateWithAnActiveClaim(): void
    {
        $update = TelegramUpdate::fromArray(['update_id' => 456]);
        $router = $this->createMock(TelegramUpdateRouter::class);
        $router->expects(self::never())->method('route');

        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects(self::once())
            ->method('claim')
            ->with(456)
            ->willReturn(TelegramUpdateInboxClaimResult::inProgress());
        $inboxStore->expects(self::never())->method('markProcessed');
        $inboxStore->expects(self::never())->method('release');

        $processor = $this->createProcessor($router, $inboxStore, $this->createMock(TelegramApiClientInterface::class));

        self::assertSame(TelegramUpdateProcessingResult::IN_PROGRESS, $processor->process($update));
    }

    public function testReleasesClaimWhenCompletionOwnershipWasLost(): void
    {
        $update = TelegramUpdate::fromArray([
            'update_id' => 457,
            'message' => [
                'message_id' => 1,
                'chat' => ['id' => 111, 'type' => 'private'],
                'from' => ['id' => 222],
                'text' => '/start',
            ],
        ]);
        $claim = new TelegramUpdateInboxClaim(457, 'owner-token');
        $router = $this->createMock(TelegramUpdateRouter::class);
        $router->expects(self::once())->method('route')->with($update);

        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects(self::once())
            ->method('claim')
            ->with(457)
            ->willReturn(TelegramUpdateInboxClaimResult::claimed($claim));
        $inboxStore->expects(self::once())->method('markProcessed')->with($claim)->willReturn(false);
        $inboxStore->expects(self::once())->method('release')->with($claim);
        $inboxStore->expects(self::never())->method('releaseForRetry');

        $processor = $this->createProcessor($router, $inboxStore, $this->createMock(TelegramApiClientInterface::class));

        self::assertSame(TelegramUpdateProcessingResult::IN_PROGRESS, $processor->process($update));
    }

    public function testRecordsRetryableFailureAfterAnUnhandledRoutingFailure(): void
    {
        $update = TelegramUpdate::fromArray([
            'update_id' => 458,
            'message' => [
                'message_id' => 1,
                'chat' => ['id' => 111, 'type' => 'private'],
                'from' => ['id' => 222],
                'text' => '/start',
            ],
        ]);
        $claim = new TelegramUpdateInboxClaim(458, 'owner-token');
        $router = $this->createMock(TelegramUpdateRouter::class);
        $router->expects(self::once())
            ->method('route')
            ->with($update)
            ->willThrowException(new \RuntimeException('Unhandled route failure.'));

        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects(self::once())
            ->method('claim')
            ->with(458)
            ->willReturn(TelegramUpdateInboxClaimResult::claimed($claim));
        $inboxStore->expects(self::never())->method('markProcessed');
        $inboxStore->expects(self::once())->method('release')->with($claim);
        $inboxStore->expects(self::never())->method('releaseForRetry');
        $inboxStore->expects(self::once())
            ->method('recordFailure')
            ->with($claim, TelegramUpdateFailureClass::PROCESSING_ERROR, 5, [
                'update_id' => 458,
                'message' => [
                    'message_id' => 1,
                    'chat' => ['id' => 111, 'type' => 'private'],
                    'from' => ['id' => 222],
                    'text' => '/start',
                ],
            ])
            ->willReturn(new TelegramUpdateInboxFailureResult(1, false));

        $processor = $this->createProcessor($router, $inboxStore, $this->createMock(TelegramApiClientInterface::class));

        self::assertSame(TelegramUpdateProcessingResult::RETRYABLE_FAILURE, $processor->process($update));
    }

    public function testQuarantinesMalformedPayloadAfterBoundedAttempts(): void
    {
        $claim = new TelegramUpdateInboxClaim(461, 'owner-token');
        $router = $this->createMock(TelegramUpdateRouter::class);
        $router->expects(self::never())->method('route');
        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects(self::once())
            ->method('claim')
            ->with(461)
            ->willReturn(TelegramUpdateInboxClaimResult::claimed($claim));
        $inboxStore->expects(self::once())
            ->method('recordFailure')
            ->with($claim, TelegramUpdateFailureClass::MALFORMED_UPDATE, 5, [
                'update_id' => 461,
            ])
            ->willReturn(new TelegramUpdateInboxFailureResult(5, true));
        $inboxStore->expects(self::never())->method('markProcessed');
        $inboxStore->expects(self::once())->method('release')->with($claim);

        $processor = $this->createProcessor($router, $inboxStore, $this->createMock(TelegramApiClientInterface::class));

        self::assertSame(TelegramUpdateProcessingResult::QUARANTINED, $processor->processPayload([
            'update_id' => 461,
            'message' => 'arbitrary user content',
            'callback_query' => 'another arbitrary value',
        ]));
    }

    public function testRejectsUpdateWithoutPositiveId(): void
    {
        $processor = $this->createProcessor(
            $this->createMock(TelegramUpdateRouter::class),
            $this->createMock(TelegramUpdateInboxStoreInterface::class),
            $this->createMock(TelegramApiClientInterface::class),
        );

        $this->expectException(InvalidArgumentException::class);
        $processor->process(TelegramUpdate::fromArray([]));
    }

    public function testStoresOnlyFieldsRequiredToReconstructAReplay(): void
    {
        $payload = [
            'update_id' => 462,
            'message' => [
                'message_id' => 7,
                'date' => 1_767_361_200,
                'chat' => ['id' => 111, 'type' => 'private', 'title' => 'private data'],
                'from' => ['id' => 222, 'first_name' => 'Ada', 'phone_number' => 'private data'],
                'text' => '/start',
                'entities' => [['type' => 'bot_command']],
            ],
            'extra' => 'private data',
        ];
        $update = TelegramUpdate::fromArray($payload);
        $claim = new TelegramUpdateInboxClaim(462, 'owner-token');
        $router = $this->createMock(TelegramUpdateRouter::class);
        $router->expects(self::once())->method('route')->with($update)->willThrowException(new \RuntimeException());

        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects(self::once())
            ->method('claim')
            ->with(462)
            ->willReturn(TelegramUpdateInboxClaimResult::claimed($claim));
        $inboxStore->expects(self::once())
            ->method('recordFailure')
            ->with($claim, TelegramUpdateFailureClass::PROCESSING_ERROR, 5, [
                'update_id' => 462,
                'message' => [
                    'message_id' => 7,
                    'chat' => ['id' => 111, 'type' => 'private'],
                    'from' => ['id' => 222, 'first_name' => 'Ada'],
                    'text' => '/start',
                ],
            ])
            ->willReturn(new TelegramUpdateInboxFailureResult(1, false));
        $inboxStore->expects(self::once())->method('release')->with($claim);

        $processor = $this->createProcessor($router, $inboxStore, $this->createMock(TelegramApiClientInterface::class));

        self::assertSame(TelegramUpdateProcessingResult::RETRYABLE_FAILURE, $processor->processPayload($payload));
    }

    public function testReplaysAQuarantinedPayloadThroughTheClaimedProcessorPath(): void
    {
        $payload = [
            'update_id' => 463,
            'message' => [
                'message_id' => 1,
                'chat' => ['id' => 111, 'type' => 'private'],
                'from' => ['id' => 222],
                'text' => '/start',
            ],
        ];
        $update = TelegramUpdate::fromArray($payload);
        $claim = new TelegramUpdateInboxClaim(463, 'replay-owner-token');
        $router = $this->createMock(TelegramUpdateRouter::class);
        $router->expects(self::once())->method('route')->with($update);
        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects(self::once())
            ->method('claimQuarantinedForReplay')
            ->with(463)
            ->willReturn(new TelegramUpdateInboxReplayClaim($claim, $payload));
        $inboxStore->expects(self::never())->method('claim');
        $inboxStore->expects(self::once())->method('markProcessed')->with($claim)->willReturn(true);
        $inboxStore->expects(self::once())->method('release')->with($claim);

        $processor = $this->createProcessor($router, $inboxStore, $this->createMock(TelegramApiClientInterface::class));

        self::assertSame(TelegramUpdateProcessingResult::PROCESSED, $processor->replayQuarantined(463));
    }

    public function testChatLockContentionLeavesUpdateClaimAvailableForRetry(): void
    {
        $update = TelegramUpdate::fromArray([
            'update_id' => 459,
            'message' => [
                'message_id' => 1,
                'chat' => ['id' => 111, 'type' => 'private'],
                'from' => ['id' => 222],
                'text' => '/start',
            ],
        ]);
        $claim = new TelegramUpdateInboxClaim(459, 'owner-token');
        $router = $this->createMock(TelegramUpdateRouter::class);
        $router->expects(self::never())->method('route');
        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects(self::once())
            ->method('claim')
            ->with(459)
            ->willReturn(TelegramUpdateInboxClaimResult::claimed($claim));
        $inboxStore->expects(self::never())->method('markProcessed');
        $inboxStore->expects(self::never())->method('release');
        $inboxStore->expects(self::once())->method('releaseForRetry')->with($claim);
        $coordinator = $this->createMock(TelegramChatFenceCoordinatorInterface::class);
        $coordinator->expects(self::once())->method('tryEnter')->with(111, 222)->willReturn(null);
        $coordinator->expects(self::never())->method('release');

        $processor = new TelegramUpdateProcessor(
            $router,
            $inboxStore,
            $this->createMock(TelegramApiClientInterface::class),
            $coordinator,
            new NullLogger(),
            5,
        );

        self::assertSame(TelegramUpdateProcessingResult::IN_PROGRESS, $processor->process($update));
    }

    public function testStaleFenceRejectionDoesNotMarkUpdateProcessed(): void
    {
        $update = TelegramUpdate::fromArray([
            'update_id' => 460,
            'message' => [
                'message_id' => 1,
                'chat' => ['id' => 111, 'type' => 'private'],
                'from' => ['id' => 222],
                'text' => '/start',
            ],
        ]);
        $claim = new TelegramUpdateInboxClaim(460, 'owner-token');
        $router = $this->createMock(TelegramUpdateRouter::class);
        $router->expects(self::once())
            ->method('route')
            ->with($update)
            ->willThrowException(CommandFenceRejectedException::stale());
        $inboxStore = $this->createMock(TelegramUpdateInboxStoreInterface::class);
        $inboxStore->expects(self::once())
            ->method('claim')
            ->with(460)
            ->willReturn(TelegramUpdateInboxClaimResult::claimed($claim));
        $inboxStore->expects(self::never())->method('markProcessed');
        $inboxStore->expects(self::once())->method('release')->with($claim);
        $inboxStore->expects(self::never())->method('releaseForRetry');
        $lease = new TelegramChatFenceLease(
            new CommandFence(CommandFence::TELEGRAM_PRIVATE_CHAT, 111, 5, PHP_INT_MAX),
            true,
        );
        $coordinator = $this->createMock(TelegramChatFenceCoordinatorInterface::class);
        $coordinator->expects(self::once())->method('tryEnter')->with(111, 222)->willReturn($lease);
        $coordinator->expects(self::never())->method('assertActive');
        $coordinator->expects(self::once())->method('release')->with($lease);
        $processor = new TelegramUpdateProcessor(
            $router,
            $inboxStore,
            $this->createMock(TelegramApiClientInterface::class),
            $coordinator,
            new NullLogger(),
            5,
        );

        self::assertSame(TelegramUpdateProcessingResult::IN_PROGRESS, $processor->process($update));
    }

    private function createProcessor(
        TelegramUpdateRouter $router,
        TelegramUpdateInboxStoreInterface $inboxStore,
        TelegramApiClientInterface $telegramClient,
    ): TelegramUpdateProcessor {
        return new TelegramUpdateProcessor(
            $router,
            $inboxStore,
            $telegramClient,
            new InMemoryTelegramChatFenceCoordinator(),
            new NullLogger(),
            5,
        );
    }
}
