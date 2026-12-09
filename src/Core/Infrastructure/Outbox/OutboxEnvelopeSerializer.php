<?php

namespace App\Core\Infrastructure\Outbox;

use DateTimeImmutable;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

final readonly class OutboxEnvelopeSerializer implements SerializerInterface
{
    #[\Override]
    public function encode(Envelope $envelope): array
    {
        $message = $envelope->getMessage();
        if (!$message instanceof OutboxEnvelope) {
            throw new \InvalidArgumentException(
                'Expected an OutboxEnvelope message; received ' . get_debug_type($message) . '.',
            );
        }

        $headers = ['type' => OutboxEnvelope::SERIALIZER_TYPE];
        if ($redeliveryStamp = $envelope->last(RedeliveryStamp::class)) {
            $headers['retry_count'] = (string) $redeliveryStamp->getRetryCount();
        }
        if ($failureStamp = $envelope->last(SentToFailureTransportStamp::class)) {
            $headers['failure_transport'] = $failureStamp->getOriginalReceiverName();
        }

        return [
            'body' => json_encode($message, JSON_THROW_ON_ERROR),
            'headers' => $headers,
        ];
    }

    #[\Override]
    public function decode(array $encodedEnvelope): Envelope
    {
        $headers = $encodedEnvelope['headers'] ?? null;
        if (
            !is_array($headers)
            || !in_array($headers['type'] ?? null, [OutboxEnvelope::SERIALIZER_TYPE, OutboxEnvelope::class], true)
        ) {
            throw new MessageDecodingFailedException('Encoded envelope is not a valid OutboxEnvelope.');
        }

        try {
            $data = json_decode($encodedEnvelope['body'], true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new MessageDecodingFailedException('Outbox envelope body is not valid JSON.', 0, $exception);
        }

        if (
            !is_array($data)
            || !is_string($data['message_id'] ?? null)
            || !is_string($data['version'] ?? null)
            || !is_string($data['occurred_at'] ?? null)
            || $data['occurred_at'] === ''
            || !is_array($data['payload'] ?? null)
        ) {
            throw new MessageDecodingFailedException('Outbox envelope body has an invalid shape.');
        }

        if ($data['version'] === OutboxEnvelope::LEGACY_VERSION) {
            $messageType = $data['event_type'] ?? null;
            $kind = OutboxMessageKind::DOMAIN_EVENT;
            $transport = OutboxTransport::DOMAIN_EVENTS;
            $idempotencyKey = null;
        } else {
            $messageType = $data['message_type'] ?? null;
            $kind = is_string($data['message_kind'] ?? null) ? OutboxMessageKind::tryFrom($data['message_kind']) : null;
            $transport = is_string($data['transport'] ?? null) ? OutboxTransport::tryFrom($data['transport']) : null;
            $idempotencyKey = $data['idempotency_key'] ?? null;
        }

        if (
            !is_string($messageType)
            || $messageType === ''
            || $kind === null
            || $transport === null
            || ($idempotencyKey !== null && !is_string($idempotencyKey))
        ) {
            throw new MessageDecodingFailedException('Outbox envelope body has an invalid message contract.');
        }

        $occurredAt = DateTimeImmutable::createFromFormat(DateTimeImmutable::ATOM, $data['occurred_at']);
        if ($occurredAt === false) {
            throw new MessageDecodingFailedException('Outbox envelope has an invalid occurred_at value.');
        }

        $message = new OutboxEnvelope(
            messageId: $data['message_id'],
            messageType: $messageType,
            payload: $data['payload'],
            occurredAt: $occurredAt,
            version: $data['version'],
            kind: $kind,
            transport: $transport,
            idempotencyKey: $idempotencyKey,
        );

        $stamps = [];
        $retryCount = $headers['retry_count'] ?? null;
        if (is_string($retryCount) && preg_match('/^\d+$/D', $retryCount) === 1 && (int) $retryCount > 0) {
            $stamps[] = new RedeliveryStamp((int) $retryCount);
        }
        $failureTransport = $headers['failure_transport'] ?? null;
        if (is_string($failureTransport) && $failureTransport !== '') {
            $stamps[] = new SentToFailureTransportStamp($failureTransport);
        }

        return new Envelope($message, $stamps);
    }
}
