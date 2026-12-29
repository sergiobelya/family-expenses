<?php

namespace App\Tests\Fixtures;

use LogicException;

final class InMemoryTelegramInteractionStateRedisStorage
{
    /** @var array<string, string> */
    private array $values = [];

    /** @var array<string, array{version: int, fence: int}> */
    private array $hashes = [];

    /** @var array<string, int> */
    private array $ttls = [];

    /**
     * @param array<array-key, mixed> $arguments
     *
     * @return list<int|string>
     */
    public function evaluate(array $arguments): array
    {
        $script = (string) ($arguments[0] ?? '');
        $keyCount = (int) ($arguments[1] ?? 0);
        $keys = array_values(array_map('strval', array_slice($arguments, 2, $keyCount)));
        $parameters = array_values(array_map('strval', array_slice($arguments, 2 + $keyCount)));

        return match (true) {
            str_contains($script, 'telegram_chat_fence_publish') => $this->publish($keys, $parameters),
            str_contains($script, 'telegram_interaction_state_read') => $this->read($keys, $parameters),
            str_contains($script, 'telegram_interaction_state_write') => $this->write($keys, $parameters),
            str_contains($script, 'telegram_interaction_state_clear') => $this->clear($keys, $parameters),
            str_contains($script, 'telegram_report_pointer_write') => $this->writeReportPointer($keys, $parameters),
            str_contains($script, 'telegram_report_pointer_delete') => $this->deleteReportPointer($keys, $parameters),
            default => throw new LogicException('Unexpected Telegram interaction-state Redis script.'),
        };
    }

    public function setRaw(string $key, string $value): void
    {
        $this->values[$key] = $value;
    }

    public function delete(string $key): void
    {
        unset($this->values[$key], $this->ttls[$key]);
    }

    public function valueFor(string $key): ?string
    {
        return $this->values[$key] ?? null;
    }

    public function ttlFor(string $key): ?int
    {
        return $this->ttls[$key] ?? null;
    }

    /** @return array{version: int, fence: int}|null */
    public function metaFor(string $key): ?array
    {
        return $this->hashes[$key] ?? null;
    }

    /**
     * @param list<string> $keys
     * @param list<string> $parameters
     *
     * @return list<int|string>
     */
    private function publish(array $keys, array $parameters): array
    {
        $metaKey = $this->required($keys, 0);
        $token = (int) $this->required($parameters, 0);
        $ttl = (int) $this->required($parameters, 1);
        $meta = $this->hashes[$metaKey] ?? ['version' => 0, 'fence' => 0];
        if ($token < $meta['fence']) {
            return [-1, $meta['version'], $meta['fence']];
        }

        $meta['fence'] = max($meta['fence'], $token);
        $this->hashes[$metaKey] = $meta;
        $this->ttls[$metaKey] = $ttl;

        return [1, $meta['version'], $meta['fence']];
    }

    /**
     * @param list<string> $keys
     * @param list<string> $parameters
     *
     * @return list<int|string>
     */
    private function read(array $keys, array $parameters): array
    {
        $stateKey = $this->required($keys, 0);
        $metaKey = $this->required($keys, 1);
        $token = (int) $this->required($parameters, 0);
        $meta = $this->hashes[$metaKey] ?? null;
        if ($meta === null || $token < $meta['fence']) {
            return [-1];
        }

        return [1, $meta['version'], $this->values[$stateKey] ?? ''];
    }

    /**
     * @param list<string> $keys
     * @param list<string> $parameters
     *
     * @return list<int|string>
     */
    private function write(array $keys, array $parameters): array
    {
        $stateKey = $this->required($keys, 0);
        $metaKey = $this->required($keys, 1);
        $token = (int) $this->required($parameters, 0);
        $expectedVersion = (int) $this->required($parameters, 1);
        $stateTtl = (int) $this->required($parameters, 2);
        $payload = $this->required($parameters, 3);
        $metaTtl = (int) $this->required($parameters, 4);
        $meta = $this->hashes[$metaKey] ?? null;
        if ($meta === null || $token < $meta['fence']) {
            return [-1];
        }
        if ($expectedVersion !== $meta['version']) {
            return [0, $meta['version']];
        }

        ++$meta['version'];
        $meta['fence'] = $token;
        $this->hashes[$metaKey] = $meta;
        $this->ttls[$metaKey] = $metaTtl;
        $this->values[$stateKey] = $payload;
        $this->ttls[$stateKey] = $stateTtl;

        return [1, $meta['version']];
    }

    /**
     * @param list<string> $keys
     * @param list<string> $parameters
     *
     * @return list<int|string>
     */
    private function clear(array $keys, array $parameters): array
    {
        $stateKey = $this->required($keys, 0);
        $metaKey = $this->required($keys, 1);
        $token = (int) $this->required($parameters, 0);
        $expectedVersion = (int) $this->required($parameters, 1);
        $metaTtl = (int) $this->required($parameters, 2);
        $meta = $this->hashes[$metaKey] ?? null;
        if ($meta === null || $token < $meta['fence']) {
            return [-1];
        }
        if ($expectedVersion !== $meta['version']) {
            return [0, $meta['version']];
        }

        ++$meta['version'];
        $meta['fence'] = $token;
        $this->hashes[$metaKey] = $meta;
        $this->ttls[$metaKey] = $metaTtl;
        unset($this->values[$stateKey], $this->ttls[$stateKey]);

        return [1, $meta['version']];
    }

    /**
     * @param list<string> $keys
     * @param list<string> $parameters
     *
     * @return list<int|string>
     */
    private function writeReportPointer(array $keys, array $parameters): array
    {
        $stateKey = $this->required($keys, 0);
        $metaKey = $this->required($keys, 1);
        $token = (int) $this->required($parameters, 0);
        $expectedVersion = (int) $this->required($parameters, 1);
        $payload = $this->required($parameters, 2);
        $stateTtl = (int) $this->required($parameters, 3);
        $metaTtl = (int) $this->required($parameters, 4);
        $meta = $this->hashes[$metaKey] ?? null;
        if ($meta === null || $token < $meta['fence']) {
            return [-1];
        }
        if ($expectedVersion !== $meta['version']) {
            return [0, $meta['version']];
        }

        ++$meta['version'];
        $meta['fence'] = $token;
        $this->hashes[$metaKey] = $meta;
        $this->ttls[$metaKey] = $metaTtl;
        $this->values[$stateKey] = $payload;
        $this->ttls[$stateKey] = $stateTtl;

        return [1, $meta['version']];
    }

    /**
     * @param list<string> $keys
     * @param list<string> $parameters
     *
     * @return list<int>
     */
    private function deleteReportPointer(array $keys, array $parameters): array
    {
        $stateKey = $this->required($keys, 0);
        $metaKey = $this->required($keys, 1);
        $token = (int) $this->required($parameters, 0);
        $expectedVersion = (int) $this->required($parameters, 1);
        $metaTtl = (int) $this->required($parameters, 2);
        $meta = $this->hashes[$metaKey] ?? null;
        if ($meta === null || $token < $meta['fence']) {
            return [-1];
        }
        if ($expectedVersion !== $meta['version']) {
            return [0, $meta['version']];
        }

        ++$meta['version'];
        $meta['fence'] = $token;
        $this->hashes[$metaKey] = $meta;
        $this->ttls[$metaKey] = $metaTtl;
        unset($this->values[$stateKey], $this->ttls[$stateKey]);

        return [1, $meta['version']];
    }

    /** @param list<string> $values */
    private function required(array $values, int $index): string
    {
        return $values[$index]
            ?? throw new LogicException('A required argument is missing from the in-memory Redis script.');
    }
}
