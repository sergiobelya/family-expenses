<?php

namespace App\Core\Infrastructure\Outbox;

interface OutboxInboxStoreInterface
{
    public function isProcessed(OutboxEnvelope $envelope): bool;

    public function claim(OutboxEnvelope $envelope): bool;
}
