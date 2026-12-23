<?php

namespace App\Reporting\Application\Message;

use App\Core\Application\CommandExecution\CommandExecutionRequestPayloadKey;
use App\Core\Application\Message\ReportingMessageInterface;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use InvalidArgumentException;

final readonly class GenerateExpenseReportMessage implements ReportingMessageInterface
{
    public const string TYPE = 'reports.generate';

    public function __construct(
        public ExpenseReportId $reportId,
        public FamilyId $familyId,
        public UserId $requestedByUserId,
        public int $generationRevision,
    ) {
        if ($generationRevision < 1) {
            throw new InvalidArgumentException('Invalid expense report generation request.');
        }
    }

    public function idempotencyKey(): string
    {
        return self::idempotencyKeyFor($this->reportId, $this->generationRevision);
    }

    public static function idempotencyKeyFor(ExpenseReportId $reportId, int $generationRevision): string
    {
        return 'reports.generate:' . $reportId . ':' . $generationRevision;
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
            'report_id' => (string) $this->reportId,
            CommandExecutionRequestPayloadKey::FAMILY_ID => (string) $this->familyId,
            CommandExecutionRequestPayloadKey::REQUESTED_BY_USER_ID => (string) $this->requestedByUserId,
            'generation_revision' => $this->generationRevision,
        ];
    }

    /** @param array<string, mixed> $payload */
    public static function fromPayload(array $payload): self
    {
        $revision = $payload['generation_revision'] ?? null;
        if (!is_int($revision)) {
            throw new InvalidArgumentException('Invalid expense report generation payload.');
        }

        return new self(
            ExpenseReportId::fromString(self::requiredString($payload, 'report_id')),
            FamilyId::fromString(self::requiredString($payload, CommandExecutionRequestPayloadKey::FAMILY_ID)),
            UserId::fromString(self::requiredString($payload, CommandExecutionRequestPayloadKey::REQUESTED_BY_USER_ID)),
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
