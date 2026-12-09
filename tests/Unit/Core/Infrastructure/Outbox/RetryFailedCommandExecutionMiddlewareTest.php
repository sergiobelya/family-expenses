<?php

namespace App\Tests\Unit\Core\Infrastructure\Outbox;

use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Infrastructure\Outbox\OutboxEnvelope;
use App\Core\Infrastructure\Outbox\OutboxMessageKind;
use App\Core\Infrastructure\Outbox\OutboxTransport;
use App\Core\Infrastructure\Outbox\RetryFailedCommandExecutionMiddleware;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;

final class RetryFailedCommandExecutionMiddlewareTest extends TestCase
{
    public function testReopensExecutionWhenASelectedFailedCommandIsDispatched(): void
    {
        $message = $this->createCommandEnvelope();
        $envelope = new Envelope($message, [new SentToFailureTransportStamp('interactive')]);
        $executionStore = $this->createMock(CommandExecutionStoreInterface::class);
        $executionStore->expects(self::once())->method('retry')->with('execution-1');

        $this->dispatch($envelope, $executionStore);
    }

    public function testDoesNotReopenExecutionBeforeTheFailureActionIsSelected(): void
    {
        $executionStore = $this->createMock(CommandExecutionStoreInterface::class);
        $executionStore->expects(self::never())->method('retry');

        $this->dispatch(new Envelope($this->createCommandEnvelope()), $executionStore);
    }

    public function testDoesNotReopenDomainEventsFromFailureTransport(): void
    {
        $event = new OutboxEnvelope(
            messageId: 'message-1',
            messageType: 'family.created',
            payload: [],
            occurredAt: new DateTimeImmutable(),
        );
        $executionStore = $this->createMock(CommandExecutionStoreInterface::class);
        $executionStore->expects(self::never())->method('retry');

        $this->dispatch(new Envelope($event, [new SentToFailureTransportStamp('domain-events')]), $executionStore);
    }

    private function dispatch(Envelope $envelope, CommandExecutionStoreInterface $executionStore): void
    {
        $nextMiddleware = $this->createMock(MiddlewareInterface::class);
        $nextMiddleware->expects(self::once())
            ->method('handle')
            ->with($envelope, self::isInstanceOf(StackInterface::class))
            ->willReturn($envelope);
        $stack = $this->createMock(StackInterface::class);
        $stack->expects(self::once())->method('next')->willReturn($nextMiddleware);

        (new RetryFailedCommandExecutionMiddleware($executionStore))->handle($envelope, $stack);
    }

    private function createCommandEnvelope(): OutboxEnvelope
    {
        return new OutboxEnvelope(
            messageId: 'message-1',
            messageType: 'expense.resolve_rate',
            payload: [],
            occurredAt: new DateTimeImmutable(),
            kind: OutboxMessageKind::APPLICATION_COMMAND,
            transport: OutboxTransport::INTERACTIVE,
            idempotencyKey: 'execution-1',
        );
    }
}
