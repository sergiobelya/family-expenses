<?php

namespace App\Core\Application\Message;

use App\Core\Application\CommandExecution\CommandExecution;

interface AsyncCommandQueueInterface
{
    public function enqueueInteractive(InteractiveMessageInterface $message, string $idempotencyKey): CommandExecution;

    public function enqueueReporting(ReportingMessageInterface $message, string $idempotencyKey): CommandExecution;
}
