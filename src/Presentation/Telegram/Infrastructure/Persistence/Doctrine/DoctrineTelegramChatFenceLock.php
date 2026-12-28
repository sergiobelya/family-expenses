<?php

namespace App\Presentation\Telegram\Infrastructure\Persistence\Doctrine;

use App\Presentation\Telegram\Inbox\TelegramChatFenceLockInterface;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use LogicException;

final readonly class DoctrineTelegramChatFenceLock implements TelegramChatFenceLockInterface
{
    public function __construct(private Connection $connection) {}

    #[\Override]
    public function tryAcquireAndIncrement(int $chatId): ?int
    {
        if ($chatId < 1) {
            throw new InvalidArgumentException('Telegram chat ID must be positive.');
        }

        if (!$this->tryAcquire($chatId)) {
            return null;
        }

        try {
            $token = $this->connection->fetchOne(
                <<<'SQL'
INSERT INTO telegram_chat_fence (chat_id, token)
VALUES (:chat_id, 1)
ON CONFLICT (chat_id) DO UPDATE
SET token = telegram_chat_fence.token + 1
RETURNING token
SQL,
                ['chat_id' => $chatId],
            );
            if ($token === false || !is_numeric($token) || (int) $token < 1) {
                throw new LogicException('PostgreSQL did not return a valid Telegram chat fence token.');
            }

            return (int) $token;
        } catch (\Throwable $exception) {
            $this->release($chatId);

            throw $exception;
        }
    }

    #[\Override]
    public function release(int $chatId): void
    {
        if (!$this->connection->isConnected()) {
            return;
        }

        $this->connection->fetchOne(
            'SELECT pg_advisory_unlock(hashtextextended(:resource, 0))',
            ['resource' => $this->resource($chatId)],
        );
    }

    private function tryAcquire(int $chatId): bool
    {
        $result = $this->connection->fetchOne(
            'SELECT pg_try_advisory_lock(hashtextextended(:resource, 0))',
            ['resource' => $this->resource($chatId)],
        );

        return $result === true || $result === 1 || $result === '1' || $result === 't';
    }

    private function resource(int $chatId): string
    {
        return 'telegram-private-chat-fence:' . $chatId;
    }
}
