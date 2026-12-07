<?php

namespace App\Core\Application\Message;

interface AsyncCommandHandlerInterface
{
    public function supports(string $commandType): bool;

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed> Prepared data for the short transactional commit phase.
     */
    public function prepare(array $payload, string $idempotencyKey): array;

    /**
     * @param array<string, mixed> $preparedData
     * @return array<string, mixed> Final command outcome.
     */
    public function commit(array $preparedData, string $idempotencyKey): array;
}
