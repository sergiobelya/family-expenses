<?php

namespace App\Tests\Unit\Reporting\Infrastructure\Persistence\Redis;

use LogicException;
use Predis\Client;

final class InMemoryReportSessionRedisClient extends Client
{
    /** @var array<string, array{value: string, ttl: int}> */
    private array $values = [];

    public string $lastKey = '';

    public function __construct() {}

    /** @param array<array-key, mixed> $arguments */
    #[\Override]
    public function __call($method, $arguments)
    {
        if ($method === 'setex') {
            [$key, $ttl, $value] = $arguments;
            $this->lastKey = (string) $key;
            $this->values[$this->lastKey] = ['value' => (string) $value, 'ttl' => (int) $ttl];

            return 'OK';
        }
        if ($method === 'get') {
            $key = (string) $arguments[0];
            $this->lastKey = $key;

            return $this->values[$key]['value'] ?? null;
        }
        if ($method === 'del') {
            $key = (string) $arguments[0];
            unset($this->values[$key]);

            return 1;
        }
        if ($method === 'eval') {
            [$script, $numberOfKeys, $key, $expectedRevision, $expectedGenerationKey, $ttl, $value] = $arguments;
            if ($numberOfKeys !== 1 || !str_contains($script, "tonumber(payload['revision'])")) {
                throw new LogicException('Unexpected report session Redis CAS script.');
            }
            $key = (string) $key;
            $this->lastKey = $key;
            $stored = $this->values[$key]['value'] ?? null;
            if (!is_string($stored)) {
                return 0;
            }
            $payload = json_decode($stored, true, 512, JSON_THROW_ON_ERROR);
            if (
                (int) ($payload['revision'] ?? -1) !== (int) $expectedRevision
                || ($payload['generation_key'] ?? null) !== ($expectedGenerationKey === '' ? null : $expectedGenerationKey)
                || (int) $ttl <= 0
            ) {
                return 0;
            }
            $this->values[$key] = ['value' => (string) $value, 'ttl' => (int) $ttl];

            return 1;
        }

        throw new LogicException(sprintf('Unexpected Redis command: %s', $method));
    }

    public function ttlFor(string $key): ?int
    {
        return $this->values[$key]['ttl'] ?? null;
    }
}
