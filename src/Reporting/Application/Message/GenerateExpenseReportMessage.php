<?php

namespace App\Reporting\Application\Message;

use App\Core\Application\Message\ReportingMessageInterface;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use InvalidArgumentException;

final readonly class GenerateExpenseReportMessage implements ReportingMessageInterface
{
    public const string TYPE = 'reports.generate';

    public function __construct(
        public string $sessionId,
        public FamilyId $familyId,
        public UserId $requestedByUserId,
        public int $privateChatId,
        public int $sessionRevision,
    ) {
        if (trim($sessionId) === '' || $privateChatId <= 0 || $sessionRevision < 0) {
            throw new InvalidArgumentException('Invalid expense report generation request.');
        }
    }

    #[\Override]
    public function getCommandType(): string
    {
        return self::TYPE;
    }

    /** @return array<string, mixed> */
    #[\Override]
    public function toPayload(): array
    {
        return [
            'session_id' => $this->sessionId,
            'family_id' => (string) $this->familyId,
            'requested_by_user_id' => (string) $this->requestedByUserId,
            'private_chat_id' => $this->privateChatId,
            'session_revision' => $this->sessionRevision,
        ];
    }

    /** @param array<string, mixed> $payload */
    public static function fromPayload(array $payload): self
    {
        $chatId = $payload['private_chat_id'] ?? null;
        $revision = $payload['session_revision'] ?? null;
        if (!is_int($chatId) || !is_int($revision)) {
            throw new InvalidArgumentException('Invalid expense report generation payload.');
        }

        return new self(
            self::requiredString($payload, 'session_id'),
            FamilyId::fromString(self::requiredString($payload, 'family_id')),
            UserId::fromString(self::requiredString($payload, 'requested_by_user_id')),
            $chatId,
            $revision,
        );
    }

    /** @param array<string, mixed> $payload */
    private static function requiredString(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;
        if (!is_string($value)) {
            throw new InvalidArgumentException('Invalid expense report generation payload.');
        }

        return $value;
    }
}
