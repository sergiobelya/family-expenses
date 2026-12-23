<?php

namespace App\Tests\Unit\Core\Infrastructure\Persistence\Doctrine\Repository;

use App\Core\Application\CommandExecution\CommandExecutionConflictException;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Infrastructure\Persistence\Doctrine\Repository\DoctrineCommandExecutionStore;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class DoctrineCommandExecutionStoreTest extends TestCase
{
    public function testStartReturnsExistingExecutionForAnIdenticalRequest(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('executeStatement')
            ->with(self::stringContains('ON CONFLICT (idempotency_key) DO NOTHING'))
            ->willReturn(0);
        $connection->expects(self::once())
            ->method('fetchAssociative')
            ->willReturn($this->row(
                status: 'pending',
                requestPayload: '{"b":2,"a":1}',
            ));

        $result = (new DoctrineCommandExecutionStore($connection))->start(
            'key-1',
            'reports.generate',
            ['a' => 1, 'b' => 2],
        );

        $execution = $result->execution;
        self::assertFalse($result->created);
        self::assertSame(CommandExecutionStatus::PENDING, $execution->status);
        self::assertEquals(['a' => 1, 'b' => 2], $execution->requestPayload);
    }

    public function testStartReportsWhenItCreatedANewExecution(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('executeStatement')->willReturn(1);
        $connection->expects(self::once())
            ->method('fetchAssociative')
            ->willReturn($this->row(status: 'pending', requestPayload: '{"report_id":"one"}'));

        $result = (new DoctrineCommandExecutionStore($connection))->start(
            'key-new',
            'reports.generate',
            ['report_id' => 'one'],
        );

        self::assertTrue($result->created);
        self::assertSame(CommandExecutionStatus::PENDING, $result->execution->status);
    }

    public function testStartRejectsReusingKeyForDifferentRequest(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturn(0);
        $connection->method('fetchAssociative')->willReturn($this->row(
            status: 'pending',
            requestPayload: '{"report_id":"one"}',
        ));

        $this->expectException(CommandExecutionConflictException::class);
        (new DoctrineCommandExecutionStore($connection))->start(
            'key-1',
            'reports.generate',
            ['report_id' => 'two'],
        );
    }

    public function testSucceedReturnsPersistedFinalOutcome(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('executeStatement')
            ->with(self::stringContains('UPDATE command_executions SET status'))
            ->willReturn(1);
        $connection->expects(self::once())
            ->method('fetchAssociative')
            ->willReturn($this->row(
                status: 'succeeded',
                requestPayload: '{}',
                outcomePayload: '{"report_id":"report-1"}',
                completedAt: '2026-12-06 12:01:00',
            ));

        $execution = (new DoctrineCommandExecutionStore($connection))->succeed(
            'key-1',
            ['report_id' => 'report-1'],
            new DateTimeImmutable('2026-12-06T12:01:00+00:00'),
        );

        self::assertSame(CommandExecutionStatus::SUCCEEDED, $execution->status);
        self::assertSame(['report_id' => 'report-1'], $execution->outcomePayload);
        self::assertNotNull($execution->completedAt);
        self::assertNull($execution->deliveredAt);
    }

    public function testFindUndeliveredForCommandUserAndFamilyFiltersBeforeApplyingLimit(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('fetchAllAssociative')
            ->with(
                self::logicalAnd(
                    self::stringContains('command_type = :command_type'),
                    self::stringContains("request_payload ->> 'requested_by_user_id' = :user_id"),
                    self::stringContains("request_payload ->> 'family_id' = :family_id"),
                    self::stringContains('ORDER BY completed_at ASC LIMIT :limit'),
                ),
                [
                    'command_type' => 'reports.generate',
                    'user_id' => 'user-target',
                    'family_id' => 'family-target',
                    'limit' => 2,
                ],
                ['limit' => ParameterType::INTEGER],
            )
            ->willReturn([
                $this->row(
                    status: 'succeeded',
                    requestPayload: '{"requested_by_user_id":"user-target","family_id":"family-target"}',
                    outcomePayload: '{"report_id":"report-1"}',
                    completedAt: '2026-12-06 12:01:00',
                ),
                $this->row(
                    status: 'failed',
                    requestPayload: '{"requested_by_user_id":"user-target","family_id":"family-target"}',
                    outcomePayload: '{"error":"rate_unavailable"}',
                    completedAt: '2026-12-06 12:02:00',
                    idempotencyKey: 'key-2',
                ),
            ]);

        $executions = (new DoctrineCommandExecutionStore($connection))->findUndeliveredForCommandAndUserAndFamily(
            'reports.generate',
            'user-target',
            'family-target',
            2,
        );

        self::assertCount(2, $executions);
        self::assertSame(CommandExecutionStatus::SUCCEEDED, $executions[0]->status);
        self::assertSame(['report_id' => 'report-1'], $executions[0]->outcomePayload);
        self::assertSame(CommandExecutionStatus::FAILED, $executions[1]->status);
        self::assertSame(['error' => 'rate_unavailable'], $executions[1]->outcomePayload);
    }

    public function testMarkDeliveredIsIdempotent(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('executeStatement')->willReturn(0);
        $connection->expects(self::once())
            ->method('fetchAssociative')
            ->willReturn($this->row(
                status: 'succeeded',
                requestPayload: '{}',
                outcomePayload: '{}',
                completedAt: '2026-12-06 12:01:00',
                deliveredAt: '2026-12-06 12:02:00',
            ));

        (new DoctrineCommandExecutionStore($connection))->markDelivered('key-1');
    }

    public function testRetryReopensOnlyFailedExecution(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('executeStatement')
            ->with(self::stringContains('status = :failed_status'))
            ->willReturn(1);

        (new DoctrineCommandExecutionStore($connection))->retry('key-1');
    }

    public function testRetryIsIdempotentWhenExecutionAlreadySucceeded(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturn(0);
        $connection->expects(self::once())
            ->method('fetchAssociative')
            ->willReturn($this->row(
                status: 'succeeded',
                requestPayload: '{}',
                outcomePayload: '{"done":true}',
                completedAt: '2026-12-06 12:01:00',
            ));

        (new DoctrineCommandExecutionStore($connection))->retry('key-1');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(
        string $status,
        string $requestPayload,
        ?string $outcomePayload = null,
        ?string $completedAt = null,
        ?string $deliveredAt = null,
        string $idempotencyKey = 'key-1',
    ): array {
        return [
            'id' => (string) Uuid::v7(),
            'idempotency_key' => $idempotencyKey,
            'command_type' => 'reports.generate',
            'request_payload' => $requestPayload,
            'status' => $status,
            'outcome_payload' => $outcomePayload,
            'created_at' => '2026-12-06 12:00:00',
            'completed_at' => $completedAt,
            'delivered_at' => $deliveredAt,
        ];
    }
}
