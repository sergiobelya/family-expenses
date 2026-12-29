<?php

namespace App\Expense\Application\Command;

use App\Core\Application\Message\AsyncCommandQueueInterface;
use App\Core\Application\Message\InteractiveMessageInterface;

final readonly class DirectAsyncCommandHandler
{
    public function __construct(private AsyncCommandQueueInterface $queue) {}

    public function __invoke(InteractiveMessageInterface $message): void
    {
        $this->queue->enqueueInteractive($message, 'fixture-key');
    }
}
