<?php

namespace App\Core\Infrastructure\Persistence\Doctrine\Repository;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionConflictException;
use App\Core\Application\CommandExecution\CommandExecutionNotFoundException;
use App\Core\Application\CommandExecution\CommandExecutionRequestPayloadKey;
use App\Core\Application\CommandExecution\CommandExecutionStartResult;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Domain\ValueObject\CommandExecutionId;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use JsonException;
use LogicException;
use Symfony\Component\Uid\Uuid;
use UnexpectedValueException;

final readonly class DoctrineCommandExecutionStore implements CommandExecutionStoreInterface
{
    public function __construct(private Connection $connection) {}

    #[\Override]
    public function start(
        string $idempotencyKey,
        string $commandType,
        array $requestPayload,
        ?DateTimeImmutable $now = null,
    ): CommandExecutionStartResult {
        $this->validateIdentifiers($idempotencyKey, $commandType);
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $created = $this->insertPending($idempotencyKey, $commandType, $requestPayload, $now);

        $row = $this->connection->fetchAssociative(
            'SELECT * FROM command_executions WHERE idempotency_key = :idempotency_key',
            ['idempotency_key' => $idempotencyKey],
        );
        if ($row === false) {
            throw new LogicException('Command execution insert did not produce a readable row.');
        }
        $execution = $this->mapRow($row);

        if (
            $execution->commandType !== $commandType
            || !$this->samePayload($execution->requestPayload, $requestPayload)
        ) {
            throw CommandExecutionConflictException::forMismatchedRequest();
        }

        return new CommandExecutionStartResult($execution, $created);
    }

    #[\Override]
    public function succeed(
        string $idempotencyKey,
        array $outcomePayload,
        ?DateTimeImmutable $now = null,
    ): CommandExecution {
        return $this->finish($idempotencyKey, CommandExecutionStatus::SUCCEEDED, $outcomePayload, $now);
    }

    #[\Override]
    public function fail(
        string $idempotencyKey,
        array $outcomePayload,
        ?DateTimeImmutable $now = null,
    ): CommandExecution {
        return $this->finish($idempotencyKey, CommandExecutionStatus::FAILED, $outcomePayload, $now);
    }

    #[\Override]
    public function findByIdempotencyKey(string $idempotencyKey): ?CommandExecution
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM command_executions WHERE idempotency_key = :idempotency_key',
            ['idempotency_key' => $idempotencyKey],
        );

        return $row === false ? null : $this->mapRow($row);
    }

    #[\Override]
    public function findUndeliveredForCommandAndUserAndFamily(
        string $commandType,
        string $userId,
        string $familyId,
        int $limit = 100,
    ): array {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT * FROM command_executions '
            . 'WHERE command_type = :command_type '
            . "AND request_payload ->> '" . CommandExecutionRequestPayloadKey::REQUESTED_BY_USER_ID . "' = :user_id "
            . "AND request_payload ->> '" . CommandExecutionRequestPayloadKey::FAMILY_ID . "' = :family_id "
            . 'AND completed_at IS NOT NULL AND delivered_at IS NULL '
            . 'ORDER BY completed_at ASC LIMIT :limit',
            [
                'command_type' => $commandType,
                'user_id' => $userId,
                'family_id' => $familyId,
                'limit' => max(1, $limit),
            ],
            ['limit' => ParameterType::INTEGER],
        );

        return array_map($this->mapRow(...), $rows);
    }

    #[\Override]
    public function markDelivered(string $idempotencyKey, ?DateTimeImmutable $now = null): void
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $updated = $this->connection->executeStatement(
            'UPDATE command_executions SET delivered_at = :delivered_at '
            . 'WHERE idempotency_key = :idempotency_key '
            . 'AND completed_at IS NOT NULL AND delivered_at IS NULL',
            [
                'idempotency_key' => $idempotencyKey,
                'delivered_at' => $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ],
        );

        if ($updated > 0) {
            return;
        }

        $execution = $this->findByIdempotencyKey($idempotencyKey);
        if ($execution === null) {
            throw new CommandExecutionNotFoundException();
        }
        if ($execution->deliveredAt !== null) {
            return;
        }

        throw CommandExecutionConflictException::forPendingDelivery();
    }

    #[\Override]
    public function retry(string $idempotencyKey): void
    {
        $updated = $this->connection->executeStatement(
            'UPDATE command_executions SET status = :pending_status, outcome_payload = NULL, '
            . 'completed_at = NULL, delivered_at = NULL '
            . 'WHERE idempotency_key = :idempotency_key AND status = :failed_status',
            [
                'pending_status' => CommandExecutionStatus::PENDING->value,
                'idempotency_key' => $idempotencyKey,
                'failed_status' => CommandExecutionStatus::FAILED->value,
            ],
        );
        if ($updated > 0) {
            return;
        }

        $execution = $this->findByIdempotencyKey($idempotencyKey);
        if ($execution === null) {
            throw new CommandExecutionNotFoundException();
        }
        // A failure-transport stamp may survive when the message returns to its original lane.
        // An at-least-once redelivery after a successful retry must remain idempotent.
    }

    /**
     * @param array<string, mixed> $outcomePayload
     */
    private function finish(
        string $idempotencyKey,
        CommandExecutionStatus $status,
        array $outcomePayload,
        ?DateTimeImmutable $now,
    ): CommandExecution {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->persistFinalOutcome($idempotencyKey, $status, $outcomePayload, $now);

        $execution = $this->findByIdempotencyKey($idempotencyKey);
        if ($execution === null) {
            throw new CommandExecutionNotFoundException();
        }
        if (
            $execution->status !== $status
            || !$this->samePayload($execution->outcomePayload ?? [], $outcomePayload)
        ) {
            throw CommandExecutionConflictException::forFinalOutcome();
        }

        return $execution;
    }

    /**
     * @param array<string, mixed> $requestPayload
     */
    private function insertPending(
        string $idempotencyKey,
        string $commandType,
        array $requestPayload,
        DateTimeImmutable $now,
    ): bool {
        return $this->connection->executeStatement(
            'INSERT INTO command_executions '
            . '(id, idempotency_key, command_type, request_payload, status, created_at) '
            . 'VALUES (:id, :idempotency_key, :command_type, CAST(:request_payload AS JSONB), :status, :created_at) '
            . 'ON CONFLICT (idempotency_key) DO NOTHING',
            [
                'id' => (string) Uuid::v7(),
                'idempotency_key' => $idempotencyKey,
                'command_type' => $commandType,
                'request_payload' => $this->encodePayload($requestPayload),
                'status' => CommandExecutionStatus::PENDING->value,
                'created_at' => $this->formatDateTime($now),
            ],
        ) === 1;
    }

    /**
     * @param array<string, mixed> $outcomePayload
     */
    private function persistFinalOutcome(
        string $idempotencyKey,
        CommandExecutionStatus $status,
        array $outcomePayload,
        DateTimeImmutable $now,
    ): void {
        $this->connection->executeStatement(
            'UPDATE command_executions SET status = :status, '
            . 'outcome_payload = CAST(:outcome_payload AS JSONB), completed_at = :completed_at '
            . 'WHERE idempotency_key = :idempotency_key AND status = :pending_status',
            [
                'status' => $status->value,
                'outcome_payload' => $this->encodePayload($outcomePayload),
                'completed_at' => $this->formatDateTime($now),
                'idempotency_key' => $idempotencyKey,
                'pending_status' => CommandExecutionStatus::PENDING->value,
            ],
        );
    }

    private function formatDateTime(DateTimeImmutable $dateTime): string
    {
        return $dateTime->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function validateIdentifiers(string $idempotencyKey, string $commandType): void
    {
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 128 || $commandType === '' || strlen($commandType) > 150) {
            throw new \InvalidArgumentException('Command execution identifiers have invalid lengths.');
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function encodePayload(array $payload): string
    {
        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @param array<string, mixed> $left
     * @param array<string, mixed> $right
     */
    private function samePayload(array $left, array $right): bool
    {
        return $this->normalizePayload($left) === $this->normalizePayload($right);
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array<array-key, mixed>
     */
    private function normalizePayload(array $payload): array
    {
        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $payload[$key] = $this->normalizePayload($value);
            }
        }

        if (!array_is_list($payload)) {
            ksort($payload);
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapRow(array $row): CommandExecution
    {
        $status = is_string($row['status'] ?? null) ? CommandExecutionStatus::tryFrom($row['status']) : null;
        if ($status === null) {
            throw new UnexpectedValueException('Stored command execution status is invalid.');
        }

        return new CommandExecution(
            id: CommandExecutionId::fromString((string) $row['id']),
            idempotencyKey: (string) $row['idempotency_key'],
            commandType: (string) $row['command_type'],
            requestPayload: $this->decodePayload($row['request_payload'], false) ?? [],
            status: $status,
            outcomePayload: $this->decodePayload($row['outcome_payload'], true),
            createdAt: $this->decodeRequiredDateTime($row['created_at']),
            completedAt: $this->decodeDateTime($row['completed_at'] ?? null),
            deliveredAt: $this->decodeDateTime($row['delivered_at'] ?? null),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodePayload(mixed $payload, bool $nullable): ?array
    {
        if ($payload === null && $nullable) {
            return null;
        }
        if (!is_string($payload)) {
            throw new UnexpectedValueException('Stored command execution payload is invalid.');
        }

        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new UnexpectedValueException('Stored command execution payload is invalid.', 0, $exception);
        }
        if (!is_array($decoded)) {
            throw new UnexpectedValueException('Stored command execution payload is not an object.');
        }

        return $decoded;
    }

    private function decodeDateTime(mixed $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new UnexpectedValueException('Stored command execution timestamp is invalid.');
        }

        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    private function decodeRequiredDateTime(mixed $value): DateTimeImmutable
    {
        return $this->decodeDateTime($value)
            ?? throw new UnexpectedValueException('Stored command execution timestamp is missing.');
    }
}
