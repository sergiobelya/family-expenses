<?php

namespace App\Core\Application\CommandExecution;

use DateTimeImmutable;

interface CommandExecutionStoreInterface
{
    /**
     * @param array<string, mixed> $requestPayload
     */
    public function start(
        string $idempotencyKey,
        string $commandType,
        array $requestPayload,
        ?DateTimeImmutable $now = null,
    ): CommandExecutionStartResult;

    /**
     * @param array<string, mixed> $outcomePayload
     */
    public function succeed(
        string $idempotencyKey,
        array $outcomePayload,
        ?DateTimeImmutable $now = null,
    ): CommandExecution;

    /**
     * @param array<string, mixed> $outcomePayload
     */
    public function fail(
        string $idempotencyKey,
        array $outcomePayload,
        ?DateTimeImmutable $now = null,
    ): CommandExecution;

    public function findByIdempotencyKey(string $idempotencyKey): ?CommandExecution;

    /**
     * @return list<CommandExecution>
     */
    public function findUndeliveredForCommandAndUserAndFamily(
        string $commandType,
        string $userId,
        string $familyId,
        int $limit = 100,
    ): array;

    public function markDelivered(string $idempotencyKey, ?DateTimeImmutable $now = null): void;

    public function retry(string $idempotencyKey): void;
}
