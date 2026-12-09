<?php

namespace App\Tests\Unit\Core\Infrastructure\Outbox;

use App\Core\Infrastructure\Outbox\OutboxEnvelope;
use App\Core\Infrastructure\Outbox\OutboxEnvelopeSerializer;
use App\Core\Infrastructure\Outbox\OutboxMessageKind;
use App\Core\Infrastructure\Outbox\OutboxTransport;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;

final class OutboxEnvelopeSerializerTest extends TestCase
{
    public function testEncodeProducesVersionedJsonEnvelopeAndDecodeRestoresIt(): void
    {
        $message = new OutboxEnvelope(
            messageId: 'message-123',
            messageType: 'family.settings_updated',
            payload: ['family_id' => 'family-123', 'name' => 'Сім’я'],
            occurredAt: new DateTimeImmutable('2026-11-06T16:00:00+00:00'),
        );
        $serializer = new OutboxEnvelopeSerializer();

        $encoded = $serializer->encode(new Envelope($message));
        $body = json_decode($encoded['body'], true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(['type' => OutboxEnvelope::SERIALIZER_TYPE], $encoded['headers'] ?? null);
        self::assertSame('message-123', $body['message_id']);
        self::assertSame('family.settings_updated', $body['message_type']);
        self::assertSame('domain_event', $body['message_kind']);
        self::assertSame('domain-events', $body['transport']);
        self::assertSame('2.0', $body['version']);
        self::assertSame('Сім’я', $body['payload']['name']);

        $decoded = $serializer->decode($encoded)->getMessage();
        self::assertEquals($message, $decoded);
    }

    public function testDecodesLegacyDomainEventEnvelope(): void
    {
        $serializer = new OutboxEnvelopeSerializer();
        $decoded = $serializer->decode([
            'body' => json_encode([
                'message_id' => 'message-legacy',
                'event_type' => 'family.created',
                'version' => '1.0',
                'occurred_at' => '2026-11-06T16:00:00+00:00',
                'payload' => [],
            ], JSON_THROW_ON_ERROR),
            'headers' => ['type' => OutboxEnvelope::class],
        ])->getMessage();

        self::assertInstanceOf(OutboxEnvelope::class, $decoded);
        self::assertSame('family.created', $decoded->messageType);
        self::assertSame(OutboxMessageKind::DOMAIN_EVENT, $decoded->kind);
        self::assertSame(OutboxTransport::DOMAIN_EVENTS, $decoded->transport);
    }

    public function testDecodesLegacyPhpCommandTypeAndEnvelopeHeader(): void
    {
        $serializer = new OutboxEnvelopeSerializer();
        $decoded = $serializer->decode([
            'body' => json_encode([
                'message_id' => 'message-legacy-command',
                'message_type' => 'App\\Currency\\Application\\RateResolution\\ResolveExchangeRateMessage',
                'message_kind' => 'application_command',
                'transport' => 'interactive',
                'idempotency_key' => 'execution-123',
                'version' => '2.0',
                'occurred_at' => '2026-11-06T16:00:00+00:00',
                'payload' => [],
            ], JSON_THROW_ON_ERROR),
            'headers' => ['type' => OutboxEnvelope::class],
        ])->getMessage();

        self::assertInstanceOf(OutboxEnvelope::class, $decoded);
        self::assertSame('rates.resolve', $decoded->messageType);
    }

    public function testRoundTripsRetryAndFailureTransportStamps(): void
    {
        $message = new OutboxEnvelope(
            messageId: 'message-123',
            messageType: 'reports.generate',
            payload: [],
            occurredAt: new DateTimeImmutable('2026-11-06T16:00:00+00:00'),
            kind: OutboxMessageKind::APPLICATION_COMMAND,
            transport: OutboxTransport::REPORTING,
            idempotencyKey: 'execution-123',
        );
        $serializer = new OutboxEnvelopeSerializer();
        $encoded = $serializer->encode(new Envelope(
            $message,
            [
                new RedeliveryStamp(4),
                new SentToFailureTransportStamp(OutboxTransport::REPORTING->value),
            ],
        ));

        self::assertSame('4', $encoded['headers']['retry_count'] ?? null);
        self::assertSame('reporting', $encoded['headers']['failure_transport'] ?? null);
        $decoded = $serializer->decode($encoded);
        self::assertSame(4, RedeliveryStamp::getRetryCountFromEnvelope($decoded));
        self::assertSame(
            'reporting',
            $decoded->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName(),
        );
    }
}
