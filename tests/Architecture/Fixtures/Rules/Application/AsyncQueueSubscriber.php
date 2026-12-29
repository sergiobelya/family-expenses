<?php

namespace App\Currency\Application\Message;

use App\Core\Application\Message\AsyncCommandQueueInterface;
use App\Core\Application\Message\InteractiveMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'event.bus')]
final readonly class AsyncQueueSubscriber
{
    public function __construct(private AsyncCommandQueueInterface $queue) {}

    public function __invoke(InteractiveMessageInterface $message): void
    {
        $this->queue->enqueueInteractive($message, 'fixture-key');
    }
}
