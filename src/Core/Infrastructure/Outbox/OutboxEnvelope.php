<?php

namespace App\Core\Infrastructure\Outbox;

use DateTimeImmutable;
use DateTimeZone;
use JsonSerializable;
use Symfony\Component\Uid\Uuid;

final readonly class OutboxEnvelope implements JsonSerializable
{
    public const string SERIALIZER_TYPE = 'outbox.envelope';
    public const string LEGACY_VERSION = '1.0';
    public const string VERSION = '2.0';
    public const array SUPPORTED_VERSIONS = [self::LEGACY_VERSION, self::VERSION];

    public string $messageType;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public string $messageId,
        string $messageType,
        public array $payload,
        public DateTimeImmutable $occurredAt,
        public string $version = self::VERSION,
        public OutboxMessageKind $kind = OutboxMessageKind::DOMAIN_EVENT,
        public OutboxTransport $transport = OutboxTransport::DOMAIN_EVENTS,
        public ?string $idempotencyKey = null,
    ) {
        $this->messageType = OutboxMessageType::canonicalize($messageType);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromOutbox(
        Uuid|string $messageId,
        string $messageType,
        array $payload,
        ?DateTimeImmutable $occurredAt = null,
        string $version = self::VERSION,
        OutboxMessageKind $kind = OutboxMessageKind::DOMAIN_EVENT,
        OutboxTransport $transport = OutboxTransport::DOMAIN_EVENTS,
        ?string $idempotencyKey = null,
    ): self {
        return new self(
            messageId: (string) $messageId,
            messageType: $messageType,
            payload: $payload,
            occurredAt: $occurredAt ?? new DateTimeImmutable('now', new DateTimeZone('UTC')),
            version: $version,
            kind: $kind,
            transport: $transport,
            idempotencyKey: $idempotencyKey,
        );
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        $data = [
            'message_id' => $this->messageId,
            'version' => $this->version,
            'occurred_at' => $this->occurredAt->format(DateTimeImmutable::ATOM),
            'payload' => $this->payload,
        ];

        if ($this->version === self::LEGACY_VERSION) {
            return ['event_type' => $this->messageType] + $data;
        }

        return [
            'message_type' => $this->messageType,
            'message_kind' => $this->kind->value,
            'transport' => $this->transport->value,
            'idempotency_key' => $this->idempotencyKey,
        ] + $data;
    }

    public function isApplicationCommand(): bool
    {
        return $this->kind === OutboxMessageKind::APPLICATION_COMMAND;
    }

    public function hasValidRouting(): bool
    {
        if ($this->version === self::LEGACY_VERSION && $this->isApplicationCommand()) {
            return false;
        }

        return match ($this->kind) {
            OutboxMessageKind::DOMAIN_EVENT
                => $this->transport === OutboxTransport::DOMAIN_EVENTS && $this->idempotencyKey === null,
            OutboxMessageKind::APPLICATION_COMMAND
                => $this->transport !== OutboxTransport::DOMAIN_EVENTS
                && $this->idempotencyKey !== null
                && $this->idempotencyKey !== '',
        };
    }
}
