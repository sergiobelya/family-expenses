<?php

namespace App\Core\Infrastructure\Messenger;

use App\Core\Application\Messenger\CommandFenceContextInterface;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Infrastructure\Outbox\CommandFenceStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Wraps Symfony Messenger bus dispatch to extract the handler result.
 *
 * Used across Presentation layer to avoid duplicating the dispatch + HandledStamp
 * extraction pattern in every flow handler and step class.
 */
final readonly class MessageBusDispatcher implements MessageBusDispatcherInterface
{
    public function __construct(
        private MessageBusInterface $commandBus,
        private MessageBusInterface $queryBus,
        private CommandFenceContextInterface $fenceContext,
    ) {}

    /**
     * Dispatch a command and return the handler result.
     */
    #[\Override]
    public function dispatchCommand(object $command): mixed
    {
        $fence = $this->fenceContext->currentFence();
        $stamps = $fence === null ? [] : [new CommandFenceStamp($fence)];
        $envelope = $this->commandBus->dispatch($command, $stamps);
        $handledStamp = $envelope->last(HandledStamp::class);
        return $handledStamp?->getResult();
    }

    /**
     * Dispatch a query and return the handler result.
     */
    #[\Override]
    public function dispatchQuery(object $query): mixed
    {
        $envelope = $this->queryBus->dispatch($query);
        $handledStamp = $envelope->last(HandledStamp::class);
        return $handledStamp?->getResult();
    }
}
