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
    public function testReportOutcomeIsNotHiddenByMoreThanOneHundredOtherCommands(): void
    {
        $connection = $this->database()->connection();
        $firstCompletedAt = new DateTimeImmutable('2026-12-01T00:00:00+00:00');

        for ($index = 0; $index < 101; ++$index) {
            $this->insertCompletedExecution(
                ResolveExchangeRateMessage::TYPE,
                ['private_chat_id' => 123456],
                'rate-' . $index,
                $firstCompletedAt->modify(sprintf('+%d seconds', $index)),
            );
        }

        $this->insertCompletedExecution(
            GenerateExpenseReportMessage::TYPE,
            ['private_chat_id' => 654321],
            'report-other-chat',
            $firstCompletedAt->modify('+101 seconds'),
        );
        $reportCompletedAt = $firstCompletedAt->modify('+102 seconds');
        $this->insertCompletedExecution(
            GenerateExpenseReportMessage::TYPE,
            ['private_chat_id' => 123456],
            'report-target',
            $reportCompletedAt,
        );

        $globallyLimitedKeys = $connection->fetchFirstColumn(
            'SELECT idempotency_key FROM command_executions '
            . 'WHERE completed_at IS NOT NULL AND delivered_at IS NULL '
            . 'ORDER BY completed_at ASC LIMIT 100',
        );
        self::assertNotContains('report-target', $globallyLimitedKeys);

        $executions = (new DoctrineCommandExecutionStore($connection))->findUndeliveredForCommandAndChat(
            GenerateExpenseReportMessage::TYPE,
            123456,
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
