<?php

namespace App\Tests\Unit\Core\Infrastructure\Outbox;

use App\Core\Infrastructure\Outbox\OutboxEnvelope;
use App\Core\Infrastructure\Persistence\Doctrine\Repository\DoctrineOutboxInboxStore;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use DateTimeImmutable;

final class DoctrineOutboxInboxStoreTest extends TestCase
{
    public function testClaimsNewEnvelope(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('executeStatement')
            ->with(self::stringContains('ON CONFLICT (message_id) DO NOTHING'))
            ->willReturn(1);

        self::assertTrue((new DoctrineOutboxInboxStore($connection))->claim($this->createEnvelope()));
    }

    public function testIdentifiesAlreadyProcessedEnvelopeBeforeClaiming(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('fetchAssociative')
            ->willReturn([
                'message_type' => 'family.created',
                'message_kind' => 'domain_event',
                'version' => OutboxEnvelope::VERSION,
            ]);

        self::assertTrue((new DoctrineOutboxInboxStore($connection))->isProcessed($this->createEnvelope()));
    }

    public function testIdentifiesAlreadyProcessedEnvelope(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturn(0);
        $connection->expects(self::once())
            ->method('fetchAssociative')
            ->willReturn([
                'message_type' => 'family.created',
                'message_kind' => 'domain_event',
                'version' => OutboxEnvelope::VERSION,
            ]);

        self::assertFalse((new DoctrineOutboxInboxStore($connection))->claim($this->createEnvelope()));
    }

    public function testRejectsReusedMessageIdForDifferentEvent(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturn(0);
        $connection->method('fetchAssociative')->willReturn([
            'message_type' => 'family.deleted',
            'message_kind' => 'domain_event',
            'version' => OutboxEnvelope::VERSION,
        ]);

        $this->expectException(UnrecoverableMessageHandlingException::class);
        (new DoctrineOutboxInboxStore($connection))->claim($this->createEnvelope());
    }

    private function createEnvelope(): OutboxEnvelope
    {
        return new OutboxEnvelope(
            messageId: 'message-123',
            messageType: 'family.created',
            payload: [],
            occurredAt: new DateTimeImmutable('2026-12-06T12:00:00+00:00'),
        );
    }
}
