<?php

namespace App\Core\Infrastructure\Outbox;

use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;

final readonly class RetryFailedCommandExecutionMiddleware implements MiddlewareInterface
{
    public function __construct(private CommandExecutionStoreInterface $executionStore) {}

    #[\Override]
    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $message = $envelope->getMessage();
        if (
            $message instanceof OutboxEnvelope
            && $message->isApplicationCommand()
            && $message->idempotencyKey !== null
            && $envelope->last(SentToFailureTransportStamp::class) !== null
        ) {
            $this->executionStore->retry($message->idempotencyKey);
        }

        return $stack->next()->handle($envelope, $stack);
    }
}
