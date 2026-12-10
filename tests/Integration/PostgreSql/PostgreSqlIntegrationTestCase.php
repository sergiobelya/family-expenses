<?php

declare(strict_types=1);

namespace App\Tests\Integration\PostgreSql;

use Doctrine\DBAL\Connection;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Throwable;

abstract class PostgreSqlIntegrationTestCase extends KernelTestCase
{
    private ?PostgreSqlTestDatabase $database = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        static::bootKernel();

        try {
            $doctrineConnection = static::getContainer()->get('doctrine')->getConnection();
            if (!$doctrineConnection instanceof Connection) {
                throw new RuntimeException('The configured database connection is not a Doctrine DBAL connection.');
            }

            $databaseUrl = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? null;
            if (!is_string($databaseUrl)) {
                throw new RuntimeException('DATABASE_URL is required for PostgreSQL integration tests.');
            }

            $this->database = PostgreSqlTestDatabase::fromApplicationConnection($doctrineConnection, $databaseUrl);
            $this->database->reset();
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'PostgreSQL integration test setup failed: ' . $exception->getMessage(),
                previous: $exception,
            );
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            $this->database->connection()->close();
        }

        parent::tearDown();
    }

    protected function database(): PostgreSqlTestDatabase
    {
        return $this->database ?? throw new RuntimeException('The PostgreSQL test database is not initialized.');
    }
}
