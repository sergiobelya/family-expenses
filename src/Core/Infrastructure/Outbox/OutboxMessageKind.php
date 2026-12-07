<?php

namespace App\Core\Infrastructure\Outbox;

enum OutboxMessageKind: string
{
    case DOMAIN_EVENT = 'domain_event';
    case APPLICATION_COMMAND = 'application_command';
}
