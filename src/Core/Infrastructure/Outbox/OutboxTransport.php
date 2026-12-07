<?php

namespace App\Core\Infrastructure\Outbox;

enum OutboxTransport: string
{
    case DOMAIN_EVENTS = 'domain-events';
    case INTERACTIVE = 'interactive';
    case REPORTING = 'reporting';
}
