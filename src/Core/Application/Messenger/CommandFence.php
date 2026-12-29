<?php

namespace App\Core\Application\Messenger;

use InvalidArgumentException;

final readonly class CommandFence
{
    public const string TELEGRAM_PRIVATE_CHAT = 'telegram.private-chat';

    public function __construct(
        public string $resourceType,
        public int $resourceId,
        public int $token,
        public int $deadlineAt,
    ) {
        if ($this->resourceType === '' || $this->resourceId < 1 || $this->token < 1 || $this->deadlineAt < 1) {
            throw new InvalidArgumentException('A command fence requires a resource, positive token, and deadline.');
        }
    }
}
