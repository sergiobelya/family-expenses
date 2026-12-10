<?php

declare(strict_types=1);

namespace App\Tests\Integration\PostgreSql;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Tools\DsnParser;
use RuntimeException;
use Throwable;

final readonly class PostgreSqlTestDatabase
{
    private function __construct(private Connection $connection, private string $connectionUrl) {}

    public static function fromApplicationConnection(Connection $connection, string $databaseUrl): self
    {
        try {
            $databaseName = (string) $connection->fetchOne('SELECT current_database()');
        } finally {
            $connection->close();
        }

        if (!self::isTestDatabaseName($databaseName)) {
            throw new RuntimeException('Integration tests require a database name ending in "_test".');
        }

        return self::connect(self::withDatabaseName($databaseUrl, $databaseName));
    }

    public static function connect(string $databaseUrl): self
    {
        $connection = null;
        try {
            $connectionParameters = (new DsnParser([
                'postgres' => 'pdo_pgsql',
                'postgresql' => 'pdo_pgsql',
            ]))->parse($databaseUrl);
            $connection = DriverManager::getConnection($connectionParameters);
            $connection->fetchOne('SELECT 1');
        } catch (Throwable $exception) {
            $connection?->close();
            throw new RuntimeException(
                'PostgreSQL integration test database is unavailable. Start the PostgreSQL service and check DATABASE_URL.',
                previous: $exception,
            );
        }

        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $connection->close();
            throw new RuntimeException('Integration tests require PostgreSQL.');
        }

        $databaseName = (string) $connection->fetchOne('SELECT current_database()');
        if (!self::isTestDatabaseName($databaseName)) {
            $connection->close();
            throw new RuntimeException('Integration tests require a database name ending in "_test".');
        }

        return new self($connection, $databaseUrl);
    }

    public function connection(): Connection
    {
        return $this->connection;
    }

    public function connectionUrl(): string
    {
        return $this->connectionUrl;
    }

    public function reset(): void
    {
        $tables = array_values(array_filter(
            $this->connection->createSchemaManager()->listTableNames(),
            static fn(string $table): bool => $table !== 'doctrine_migration_versions',
        ));

        if ($tables === []) {
            return;
        }

        $quotedTables = array_map($this->connection->quoteIdentifier(...), $tables);
        $this->connection->executeStatement(
            'TRUNCATE TABLE ' . implode(', ', $quotedTables) . ' RESTART IDENTITY CASCADE',
        );
    }

    private static function isTestDatabaseName(string $databaseName): bool
    {
        return preg_match('/_test$/D', $databaseName) === 1;
    }

    private static function withDatabaseName(string $databaseUrl, string $databaseName): string
    {
        $parts = parse_url($databaseUrl);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new RuntimeException('DATABASE_URL must be a PostgreSQL URL for integration tests.');
        }

        $authority = '';
        if (isset($parts['user'])) {
            $authority .= $parts['user'];
            if (isset($parts['pass'])) {
                $authority .= ':' . $parts['pass'];
            }
            $authority .= '@';
        }

        $authority .= $parts['host'];
        if (isset($parts['port'])) {
            $authority .= ':' . $parts['port'];
        }

        $query = isset($parts['query']) ? '?' . $parts['query'] : '';

        return $parts['scheme'] . '://' . $authority . '/' . rawurlencode($databaseName) . $query;
    }
}
