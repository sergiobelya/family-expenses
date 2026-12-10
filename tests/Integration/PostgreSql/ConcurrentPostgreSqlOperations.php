<?php

declare(strict_types=1);

namespace App\Tests\Integration\PostgreSql;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use RuntimeException;
use Throwable;

final readonly class ConcurrentPostgreSqlOperations
{
    private const WORKER_COUNT = 2;

    public function __construct(private PostgreSqlTestDatabase $database) {}

    /**
     * @param callable(Connection, PostgreSqlOperationContext): array<string, bool|int|string|null> $first
     * @param callable(Connection, PostgreSqlOperationContext): array<string, bool|int|string|null> $second
     * @param (callable(int, string, callable(int): void): void)|null $onPause
     *
     * @return array{
     *     first: array<string, bool|int|string|null>,
     *     second: array<string, bool|int|string|null>,
     * }
     */
    public function run(callable $first, callable $second, ?callable $onPause = null): array
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            throw new RuntimeException('Concurrent PostgreSQL tests require the pcntl and posix extensions.');
        }

        $connectionUrl = $this->database->connectionUrl();
        $this->database->connection()->close();
        $operations = [$first, $second];
        /** @var list<array{0: resource, 1: resource}> $sockets */
        $sockets = [];

        for ($index = 0; $index < self::WORKER_COUNT; $index++) {
            /** @var array{0: resource, 1: resource}|false $pair */
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            if ($pair === false) {
                throw new RuntimeException('Could not create worker communication sockets.');
            }

            $sockets[] = $pair;
        }

        $children = [];
        $responses = [];
        /** @var array<int, string> $pausedWorkers */
        $pausedWorkers = [];
        $deadline = microtime(true) + 15.0;
        $releaseWorker = function (int $workerIndex) use (&$pausedWorkers, $sockets): void {
            if (!isset($pausedWorkers[$workerIndex])) {
                throw new RuntimeException('Cannot release a PostgreSQL worker that is not paused.');
            }

            if (fwrite($sockets[$workerIndex][0], "continue\n") === false) {
                throw new RuntimeException('Could not release a PostgreSQL worker from its named barrier.');
            }

            unset($pausedWorkers[$workerIndex]);
        };

        try {
            foreach ($operations as $index => $operation) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    throw new RuntimeException('Could not start a concurrent PostgreSQL worker.');
                }

                if ($pid === 0) {
                    $this->runWorker($index, $sockets, $connectionUrl, $operation);
                }

                $children[$index] = $pid;
            }

            foreach ($sockets as $pair) {
                if (fwrite($pair[0], "start\n") === false) {
                    throw new RuntimeException('Could not release the PostgreSQL workers from their start barrier.');
                }
            }

            while (count($responses) < self::WORKER_COUNT) {
                $readSockets = [];
                foreach ($sockets as $index => $pair) {
                    if (!array_key_exists($index, $responses)) {
                        $readSockets[] = $pair[0];
                    }
                }

                $remainingTime = $deadline - microtime(true);
                if ($remainingTime <= 0) {
                    throw new RuntimeException('Concurrent PostgreSQL operations exceeded the 15-second timeout.');
                }

                $seconds = (int) $remainingTime;
                $microseconds = (int) (($remainingTime - (float) $seconds) * 1_000_000.0);
                $writeSockets = null;
                $exceptSockets = null;
                $readyCount = stream_select($readSockets, $writeSockets, $exceptSockets, $seconds, $microseconds);
                if ($readyCount === false || $readyCount === 0) {
                    throw new RuntimeException('Concurrent PostgreSQL operations exceeded the 15-second timeout.');
                }

                foreach ($readSockets as $readySocket) {
                    $index = $this->socketIndex($sockets, $readySocket);
                    $message = $this->readWorkerMessage($readySocket);

                    if ($message['type'] === 'pause') {
                        if (!is_string($message['name'] ?? null) || $message['name'] === '') {
                            throw new RuntimeException('A PostgreSQL worker requested a barrier without a name.');
                        }

                        $pausedWorkers[$index] = $message['name'];
                        if ($onPause !== null) {
                            $onPause($index, $message['name'], $releaseWorker);
                        } elseif (count($pausedWorkers) === self::WORKER_COUNT) {
                            if (count(array_unique($pausedWorkers)) !== 1) {
                                throw new RuntimeException('Concurrent PostgreSQL workers paused at different named barriers.');
                            }

                            foreach (array_keys($pausedWorkers) as $pausedIndex) {
                                $releaseWorker($pausedIndex);
                            }
                        }

                        continue;
                    }

                    if ($message['type'] !== 'result') {
                        throw new RuntimeException('A PostgreSQL worker returned an unknown message.');
                    }

                    if (($message['success'] ?? false) !== true) {
                        throw new RuntimeException('Concurrent PostgreSQL operation failed: ' . ($message['error'] ?? 'Unknown worker error.'));
                    }

                    if (!is_array($message['result'] ?? null)) {
                        throw new RuntimeException('A PostgreSQL worker returned an invalid result.');
                    }

                    $responses[$index] = $message['result'];
                }
            }

            foreach ($children as $index => $pid) {
                $status = 0;
                pcntl_waitpid($pid, $status);
                unset($children[$index]);

                if (!pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
                    throw new RuntimeException('A concurrent PostgreSQL worker exited unsuccessfully.');
                }
            }
        } finally {
            foreach ($children as $pid) {
                posix_kill($pid, SIGTERM);
                pcntl_waitpid($pid, $status);
            }

            foreach ($sockets as $pair) {
                if (is_resource($pair[0])) {
                    fclose($pair[0]);
                }

                if (is_resource($pair[1])) {
                    fclose($pair[1]);
                }
            }
        }

        return [
            'first' => $responses[0],
            'second' => $responses[1],
        ];
    }

    /**
     * @param array<int, array{0: resource, 1: resource}> $sockets
     * @param string $connectionUrl
     * @param callable(Connection, PostgreSqlOperationContext): array<string, bool|int|string|null> $operation
     */
    private function runWorker(int $workerIndex, array $sockets, string $connectionUrl, callable $operation): never
    {
        foreach ($sockets as $index => $pair) {
            if ($index === $workerIndex) {
                if (is_resource($pair[0])) {
                    fclose($pair[0]);
                }

                continue;
            }

            if (is_resource($pair[0])) {
                fclose($pair[0]);
            }

            if (is_resource($pair[1])) {
                fclose($pair[1]);
            }
        }

        $socket = $sockets[$workerIndex][1];
        $connection = null;

        try {
            if (fgets($socket) !== "start\n") {
                throw new RuntimeException('Worker did not receive the start signal.');
            }

            $connectionParameters = (new DsnParser([
                'postgres' => 'pdo_pgsql',
                'postgresql' => 'pdo_pgsql',
            ]))->parse($connectionUrl);
            $connection = DriverManager::getConnection($connectionParameters);
            $connection->fetchOne('SELECT 1');
            $context = new PostgreSqlOperationContext($socket);
            $message = ['type' => 'result', 'success' => true, 'result' => $operation($connection, $context)];
        } catch (Throwable $exception) {
            $message = ['type' => 'result', 'success' => false, 'error' => $exception::class . ': ' . $exception->getMessage()];
        } finally {
            $connection?->close();
        }

        fwrite($socket, json_encode($message, JSON_THROW_ON_ERROR) . "\n");
        fclose($socket);
        exit($message['success'] ? 0 : 1);
    }

    /**
     * @param array<int, array{0: resource, 1: resource}> $sockets
     */
    private function socketIndex(array $sockets, mixed $socket): int
    {
        foreach ($sockets as $index => $pair) {
            if ($pair[0] === $socket) {
                return $index;
            }
        }

        throw new RuntimeException('Could not identify a PostgreSQL worker socket.');
    }

    /**
     * @param resource $socket
     *
     * @return array<string, mixed>
     */
    private function readWorkerMessage($socket): array
    {
        $line = fgets($socket);
        if ($line === false) {
            throw new RuntimeException('A PostgreSQL worker closed its communication socket unexpectedly.');
        }

        $message = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($message) || !is_string($message['type'] ?? null)) {
            throw new RuntimeException('A PostgreSQL worker returned an invalid message.');
        }

        return $message;
    }
}
