<?php

namespace App\Core\Infrastructure\Outbox;

interface OutboxEventConsumerInterface
{
    public function supports(string $eventType): bool;

    public function handle(OutboxEnvelope $envelope): void;
}
