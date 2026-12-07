<?php

namespace App\Core\Application\Message;

interface AsyncCommandMessageInterface
{
    public function getCommandType(): string;

    /** @return array<string, mixed> */
    public function toPayload(): array;
}
