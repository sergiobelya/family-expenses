<?php

namespace App\Core\Infrastructure\Persistence\Doctrine\Repository;

use App\Core\Infrastructure\Outbox\OutboxEnvelope;
use App\Core\Infrastructure\Outbox\OutboxInboxStoreInterface;
use App\Core\Infrastructure\Outbox\OutboxMessageType;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

final readonly class DoctrineOutboxInboxStore implements OutboxInboxStoreInterface
{
    public function __construct(private Connection $connection) {}

    #[\Override]
    public function isProcessed(OutboxEnvelope $envelope): bool
    {
        $existing = $this->connection->fetchAssociative(
            'SELECT message_type, message_kind, version FROM outbox_inbox_messages WHERE message_id = :message_id',
            ['message_id' => $envelope->messageId],
        );
        if ($existing === false) {
            return false;
        }

        $this->assertMatches($envelope, $existing);

        return true;
    }

    #[\Override]
    public function claim(OutboxEnvelope $envelope): bool
    {
        $inserted = $this->connection->executeStatement(
            'INSERT INTO outbox_inbox_messages (message_id, message_type, message_kind, version, processed_at) '
            . 'VALUES (:message_id, :message_type, :message_kind, :version, :processed_at) '
            . 'ON CONFLICT (message_id) DO NOTHING',
            [
                'message_id' => $envelope->messageId,
                'message_type' => $envelope->messageType,
                'message_kind' => $envelope->kind->value,
                'version' => $envelope->version,
                'processed_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
            ],
        );

        if ($inserted === 1) {
            return true;
        }

        $existing = $this->connection->fetchAssociative(
            'SELECT message_type, message_kind, version FROM outbox_inbox_messages WHERE message_id = :message_id',
            ['message_id' => $envelope->messageId],
        );

        if ($existing === false) {
            throw new UnrecoverableMessageHandlingException('Outbox message ID was reused for a different event.');
        }

        $this->assertMatches($envelope, $existing);

        return false;
    }

    /**
     * @param array<string, mixed> $existing
     */
    private function assertMatches(OutboxEnvelope $envelope, array $existing): void
    {
        if (
            OutboxMessageType::canonicalize((string) $existing['message_type']) !== $envelope->messageType
            || $existing['message_kind'] !== $envelope->kind->value
            || $existing['version'] !== $envelope->version
        ) {
            throw new UnrecoverableMessageHandlingException('Outbox message ID was reused for a different event.');
        }
    }
}
