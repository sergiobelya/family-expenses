<?php

namespace App\Tests\Fixtures;

use BadMethodCallException;
use Predis\Client;

final class InMemoryTelegramChatFenceTestRedisClient extends Client
{
    private InMemoryTelegramInteractionStateRedisStorage $storage;

    public function __construct()
    {
        parent::__construct();
        $this->storage = new InMemoryTelegramInteractionStateRedisStorage();
    }

    /** @param array<array-key, mixed> $arguments */
    #[\Override]
    public function __call($method, $arguments)
    {
        if ($method === 'eval') {
            return $this->storage->evaluate($arguments);
        }
        if ($method === 'get') {
            return $this->storage->valueFor((string) $arguments[0]);
        }
        if ($method === 'del') {
            $this->storage->delete((string) $arguments[0]);

            return 1;
        }

        throw new BadMethodCallException('Unexpected Redis command.');
    }

    public function valueFor(string $key): ?string
    {
        return $this->storage->valueFor($key);
    }
}
