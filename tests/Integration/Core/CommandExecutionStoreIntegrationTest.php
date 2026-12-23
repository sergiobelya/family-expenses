<?php

declare(strict_types=1);

namespace App\Tests\Integration\Core;

use App\Core\Infrastructure\Persistence\Doctrine\Repository\DoctrineCommandExecutionStore;
use App\Currency\Application\RateResolution\ResolveExchangeRateMessage;
use App\Reporting\Application\Message\GenerateExpenseReportMessage;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Uid\Uuid;

final class CommandExecutionStoreIntegrationTest extends PostgreSqlIntegrationTestCase
{
    public function testScopedUndeliveredLookupIndexIsCreated(): void
    {
        $connection = $this->database()->connection();
        $indexName = 'idx_command_executions_undelivered_by_command_user_family';
        $indexDefinition = $connection->fetchOne(
            'SELECT indexdef FROM pg_indexes WHERE schemaname = current_schema() AND indexname = :index_name',
            ['index_name' => $indexName],
        );

        self::assertIsString($indexDefinition);
        $previousPosition = -1;
        foreach (['command_type', 'requested_by_user_id', 'family_id', 'completed_at'] as $column) {
            $position = strpos($indexDefinition, $column);
            self::assertNotFalse($position);
            self::assertGreaterThan($previousPosition, $position);
            $previousPosition = (int) $position;
        }
        self::assertStringContainsString('completed_at IS NOT NULL', $indexDefinition);
        self::assertStringContainsString('delivered_at IS NULL', $indexDefinition);

        $legacyIndexDefinition = $connection->fetchOne(
            'SELECT indexdef FROM pg_indexes WHERE schemaname = current_schema() AND indexname = :index_name',
            ['index_name' => 'idx_command_executions_undelivered'],
        );
        self::assertFalse($legacyIndexDefinition);
    }

    public function testReportOutcomeIsNotHiddenByOtherCommandsOrFamilies(): void
    {
        $connection = $this->database()->connection();
        $firstCompletedAt = new DateTimeImmutable('2026-12-01T00:00:00+00:00');

        for ($index = 0; $index < 101; ++$index) {
            $this->insertCompletedExecution(
                ResolveExchangeRateMessage::TYPE,
                ['requested_by_user_id' => 'user-target', 'family_id' => 'family-target'],
                'rate-' . $index,
                $firstCompletedAt->modify(sprintf('+%d seconds', $index)),
            );
        }

        for ($index = 0; $index < 101; ++$index) {
            $this->insertCompletedExecution(
                GenerateExpenseReportMessage::TYPE,
                ['requested_by_user_id' => 'user-target', 'family_id' => 'family-other'],
                'report-other-family-' . $index,
                $firstCompletedAt->modify(sprintf('+%d seconds', 101 + $index)),
            );
        }

        $this->insertCompletedExecution(
            GenerateExpenseReportMessage::TYPE,
            ['requested_by_user_id' => 'user-other', 'family_id' => 'family-target'],
            'report-other-chat',
            $firstCompletedAt->modify('+101 seconds'),
        );
        $reportCompletedAt = $firstCompletedAt->modify('+102 seconds');
        $this->insertCompletedExecution(
            GenerateExpenseReportMessage::TYPE,
            ['requested_by_user_id' => 'user-target', 'family_id' => 'family-target'],
            'report-target',
            $reportCompletedAt,
        );

        $globallyLimitedKeys = $connection->fetchFirstColumn(
            'SELECT idempotency_key FROM command_executions '
            . 'WHERE completed_at IS NOT NULL AND delivered_at IS NULL '
            . 'ORDER BY completed_at ASC LIMIT 100',
        );
        self::assertNotContains('report-target', $globallyLimitedKeys);

        $executions = (new DoctrineCommandExecutionStore($connection))->findUndeliveredForCommandAndUserAndFamily(
            GenerateExpenseReportMessage::TYPE,
            'user-target',
            'family-target',
        );

        self::assertCount(1, $executions);
        self::assertSame('report-target', $executions[0]->idempotencyKey);
    }

    /** @param array<string, mixed> $requestPayload */
    private function insertCompletedExecution(
        string $commandType,
        array $requestPayload,
        string $idempotencyKey,
        DateTimeImmutable $completedAt,
    ): void {
        $timestamp = $completedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $this->database()->connection()->executeStatement(
            'INSERT INTO command_executions '
            . '(id, idempotency_key, command_type, request_payload, status, outcome_payload, created_at, completed_at) '
            . 'VALUES (:id, :idempotency_key, :command_type, CAST(:request_payload AS JSONB), '
            . ':status, CAST(:outcome_payload AS JSONB), :created_at, :completed_at)',
            [
                'id' => (string) Uuid::v7(),
                'idempotency_key' => $idempotencyKey,
                'command_type' => $commandType,
                'request_payload' => json_encode($requestPayload, JSON_THROW_ON_ERROR),
                'status' => 'succeeded',
                'outcome_payload' => '{"completed":true}',
                'created_at' => $timestamp,
                'completed_at' => $timestamp,
            ],
        );
    }
}
