<?php

namespace App\Tests\Unit\Presentation\Telegram\Inbox;

use App\Core\Application\Messenger\CommandFenceRejectedException;
use App\Presentation\Telegram\Inbox\TelegramChatFenceCoordinator;
use App\Presentation\Telegram\Inbox\TelegramChatFenceLockInterface;
use App\Presentation\Telegram\Inbox\TelegramChatFencePublisherInterface;
use App\Presentation\Telegram\Interaction\TelegramChatFenceContext;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

final class TelegramChatFenceCoordinatorTest extends TestCase
{
    public function testUnavailableChatLockReturnsRetryableContentionWithoutPublishingFence(): void
    {
        $lock = $this->createMock(TelegramChatFenceLockInterface::class);
        $lock->expects(self::once())->method('tryAcquireAndIncrement')->with(111)->willReturn(null);
        $lock->expects(self::never())->method('release');
        $publisher = $this->createMock(TelegramChatFencePublisherInterface::class);
        $publisher->expects(self::never())->method('publish');
        $context = new TelegramChatFenceContext(new MockClock(new DateTimeImmutable('2026-12-27T12:00:00+00:00')));

        $lease = $this->createCoordinator($lock, $publisher, $context)->tryEnter(111, 222);

        self::assertNull($lease);
        self::assertFalse($context->isActive());
    }

    public function testAcquiredFenceHasConfiguredDeadlineAndIsReleased(): void
    {
        $clock = new MockClock(new DateTimeImmutable('2026-12-27T12:00:00+00:00'));
        $lock = $this->createMock(TelegramChatFenceLockInterface::class);
        $lock->expects(self::once())->method('tryAcquireAndIncrement')->with(111)->willReturn(4);
        $lock->expects(self::once())->method('release')->with(111);
        $publisher = $this->createMock(TelegramChatFencePublisherInterface::class);
        $publisher->expects(self::once())
            ->method('publish')
            ->with(self::callback(static fn($fence): bool
                => $fence->token === 4 && $fence->deadlineAt === (new DateTimeImmutable('2026-12-27T12:04:00+00:00'))->getTimestamp()), 600)
            ->willReturn(0);
        $context = new TelegramChatFenceContext($clock);
        $coordinator = $this->createCoordinator($lock, $publisher, $context);

        $lease = $coordinator->tryEnter(111, 222);
        self::assertNotNull($lease);
        self::assertTrue($lease->ownsLock);
        self::assertSame(0, $context->currentStateVersion());
        $coordinator->assertActive($lease);

        $clock->sleep(240);
        $rejected = false;
        try {
            $coordinator->assertActive($lease);
        } catch (CommandFenceRejectedException) {
            $rejected = true;
        }

        self::assertTrue($rejected);
        $coordinator->release($lease);
        self::assertFalse($context->isActive());
    }

    public function testPublisherFailureReleasesTheDatabaseSessionLock(): void
    {
        $lock = $this->createMock(TelegramChatFenceLockInterface::class);
        $lock->expects(self::once())->method('tryAcquireAndIncrement')->with(111)->willReturn(4);
        $lock->expects(self::once())->method('release')->with(111);
        $publisher = $this->createMock(TelegramChatFencePublisherInterface::class);
        $publisher->expects(self::once())
            ->method('publish')
            ->willThrowException(new RuntimeException('Redis is unavailable.'));
        $context = new TelegramChatFenceContext(new MockClock());

        $this->expectException(RuntimeException::class);
        $this->createCoordinator($lock, $publisher, $context)->tryEnter(111, 222);
    }

    public function testMetadataTtlMustExceedTheLeaseAndHandlerDeadline(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('metadata TTL');
        new TelegramChatFenceCoordinator(
            $this->createMock(TelegramChatFenceLockInterface::class),
            $this->createMock(TelegramChatFencePublisherInterface::class),
            new TelegramChatFenceContext(new MockClock()),
            new MockClock(),
            300,
            240,
            540,
        );
    }

    private function createCoordinator(
        TelegramChatFenceLockInterface $lock,
        TelegramChatFencePublisherInterface $publisher,
        TelegramChatFenceContext $context,
    ): TelegramChatFenceCoordinator {
        return new TelegramChatFenceCoordinator($lock, $publisher, $context, new MockClock('2026-12-27T12:00:00+00:00'), 300, 240, 600);
    }
}
