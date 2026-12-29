<?php

namespace App\Tests\Unit\Presentation\Telegram\Infrastructure\Persistence\Redis;

use LogicException;
use Predis\Client;
use App\Tests\Fixtures\InMemoryTelegramInteractionStateRedisStorage;

final class InMemoryInteractionStateRedisClient extends Client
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

        if ($method === 'setex') {
            [$key, $ttl, $value] = $arguments;
            $this->storage->setRaw((string) $key, (string) $value);

            return null;
        }

        if ($method === 'del') {
            $this->storage->setRaw((string) $arguments[0], '');

            return 1;
        }

        throw new LogicException(sprintf('Unexpected Redis command: %s', $method));
    }

    public function setRaw(string $key, string $value): void
    {
        $this->storage->setRaw($key, $value);
    }

    public function valueFor(string $key): ?string
    {
        return $this->storage->valueFor($key);
    }

    public function ttlFor(string $key): ?int
    {
        return $this->storage->ttlFor($key);
    }

    /** @return array{version: int, fence: int}|null */
    public function metaFor(string $key): ?array
    {
        return $this->storage->metaFor($key);
    }
}
