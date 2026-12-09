<?php

namespace App\Core\Domain\Event;

interface AsyncDomainEventInterface extends DomainEventInterface
{
    /**
     * Return a stable, language-neutral event identifier, never a PHP class name.
     */
    public function getEventName(): string;

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array;
}
