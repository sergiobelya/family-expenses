<?php

namespace App\Presentation\Fixture;

use App\Core\Application\Message\AsyncCommandQueueInterface;
use App\Core\Application\Message\InteractiveMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class DirectAsyncDispatchFixture
{
    public function __construct(private AsyncCommandQueueInterface $queue) {}

    public function dispatch(InteractiveMessageInterface $message): void
    {
        $this->queue->enqueueInteractive($message, 'fixture-key');
    }
}
