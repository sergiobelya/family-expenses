<?php

namespace App\Tests\Unit\Core\Infrastructure\Outbox;

use App\Core\Infrastructure\Outbox\PostgresCommandExecutionLock;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class PostgresCommandExecutionLockTest extends TestCase
{
    public function testAcquiresSessionAdvisoryLockForIdempotencyKey(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('fetchOne')
            ->with(self::stringContains('pg_try_advisory_lock'), [
                'resource' => 'command-execution:execution-1',
            ])
            ->willReturn('1');

        self::assertTrue((new PostgresCommandExecutionLock($connection))->acquire('execution-1'));
    }

    public function testUsesAStableResourceNameWhenReleasingTheLock(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('fetchOne')
            ->with(
                self::stringContains('pg_advisory_unlock'),
                ['resource' => 'command-execution:execution-1'],
            )
            ->willReturn('t');

        (new PostgresCommandExecutionLock($connection))->release('execution-1');
    }

    public function testReportsWhenAnotherWorkerHoldsTheLock(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('fetchOne')->willReturn('0');

        self::assertFalse((new PostgresCommandExecutionLock($connection))->acquire('execution-1'));
    }
}
