<?php

namespace App\Core\Application\Message;

interface AsyncCommandMessageInterface
{
    /**
     * Return a stable, language-neutral protocol identifier, never a PHP class name.
     */
    public function getCommandType(): string;

    /** @return array<string, mixed> */
    public function toPayload(): array;
}
