<?php

namespace App\Family\Application\Event;

use App\Core\Application\Message\AsyncCommandQueueInterface;
use App\Core\Application\Message\InteractiveMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class TransactionalAsyncCommandHandler
{
    public function __construct(private AsyncCommandQueueInterface $queue) {}

    public function __invoke(InteractiveMessageInterface $message): void
    {
        $this->queue->enqueueInteractive($message, 'fixture-key');
    }
}
