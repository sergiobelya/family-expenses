<?php

namespace App\Core\Application\CommandExecution;

use App\Core\Domain\ValueObject\CommandExecutionId;
use DateTimeImmutable;

final readonly class CommandExecution
{
    /**
     * @param array<string, mixed> $requestPayload
     * @param array<string, mixed>|null $outcomePayload
     */
    public function __construct(
        public CommandExecutionId $id,
        public string $idempotencyKey,
        public string $commandType,
        public array $requestPayload,
        public CommandExecutionStatus $status,
        public ?array $outcomePayload,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $completedAt,
        public ?DateTimeImmutable $deliveredAt,
    ) {}
}
