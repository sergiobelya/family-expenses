<?php

namespace App\Reporting\Application\Service;

use App\Core\Application\Message\AsyncCommandQueueInterface;
use App\Core\Application\Message\InteractiveMessageInterface;

final readonly class DirectAsyncQueueService
{
    public function __construct(private AsyncCommandQueueInterface $queue) {}

    public function enqueue(InteractiveMessageInterface $message): void
    {
        $this->queue->enqueueInteractive($message, 'fixture-key');
    }
}
