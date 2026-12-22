<?php

namespace App\Tests\Unit\Presentation\Telegram\Infrastructure\Persistence\Redis;

use LogicException;
use Predis\Client;

final class InMemoryInteractionStateRedisClient extends Client
{
    /** @var array<string, string> */
    private array $values = [];

    /** @var array<string, int> */
    private array $ttls = [];

    /** @param array<array-key, mixed> $arguments */
    #[\Override]
    public function __call($method, $arguments)
    {
        if ($method === 'get') {
            return $this->values[(string) $arguments[0]] ?? null;
        }

        if ($method === 'setex') {
            [$key, $ttl, $value] = $arguments;
            $this->values[(string) $key] = (string) $value;
            $this->ttls[(string) $key] = (int) $ttl;

            return null;
        }

        if ($method === 'del') {
            $key = (string) $arguments[0];
            unset($this->values[$key], $this->ttls[$key]);

            return 1;
        }

        throw new LogicException(sprintf('Unexpected Redis command: %s', $method));
    }

    public function setRaw(string $key, string $value): void
    {
        $this->values[$key] = $value;
    }

    public function valueFor(string $key): ?string
    {
        return $this->values[$key] ?? null;
    }

    public function ttlFor(string $key): ?int
    {
        return $this->ttls[$key] ?? null;
    }
}
