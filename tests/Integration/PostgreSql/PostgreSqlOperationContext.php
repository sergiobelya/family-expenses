<?php

declare(strict_types=1);

namespace App\Tests\Integration\PostgreSql;

use InvalidArgumentException;
use RuntimeException;

final class PostgreSqlOperationContext
{
    /** @var resource */
    private $socket;

    /**
     * @param resource $socket
     */
    public function __construct($socket)
    {
        $this->socket = $socket;
    }

    public function pauseAt(string $name): void
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('A PostgreSQL barrier name must not be empty.');
        }

        $message = json_encode(['type' => 'pause', 'name' => $name], JSON_THROW_ON_ERROR) . "\n";
        if (fwrite($this->socket, $message) === false) {
            throw new RuntimeException('Could not request a PostgreSQL worker barrier.');
        }

        if (fgets($this->socket) !== "continue\n") {
            throw new RuntimeException('The PostgreSQL worker was not released from its named barrier.');
        }
    }
}
