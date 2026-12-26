<?php

namespace App\Reporting\Application\Message;

use App\Core\Application\CommandExecution\CommandExecutionRequestPayloadKey;
use App\Core\Application\Message\ReportingMessageInterface;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use InvalidArgumentException;

final readonly class ExportExpenseReportCsvMessage implements ReportingMessageInterface
{
    public const string TYPE = 'reports.export.csv';

    public function __construct(
        public ExpenseReportId $reportId,
        public FamilyId $familyId,
        public UserId $requestedByUserId,
        public int $reportRevision,
        public string $exportRequestId,
    ) {
        if ($reportRevision < 1 || preg_match('/\A[a-f0-9]{32}\z/', $exportRequestId) !== 1) {
            throw new InvalidArgumentException('Invalid expense report CSV export request.');
        }
    }

    public function idempotencyKey(): string
    {
        return self::idempotencyKeyFor($this->reportId, $this->exportRequestId);
    }

    public static function idempotencyKeyFor(ExpenseReportId $reportId, string $exportRequestId): string
    {
        return self::TYPE . ':' . $reportId . ':' . $exportRequestId;
    }

    #[\Override]
    public function getCommandType(): string
    {
        return self::TYPE;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function toPayload(): array
    {
        return [
            'report_id' => (string) $this->reportId,
            CommandExecutionRequestPayloadKey::FAMILY_ID => (string) $this->familyId,
            CommandExecutionRequestPayloadKey::REQUESTED_BY_USER_ID => (string) $this->requestedByUserId,
            'report_revision' => $this->reportRevision,
            'export_request_id' => $this->exportRequestId,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromPayload(array $payload): self
    {
        $revision = $payload['report_revision'] ?? null;
        if (!is_int($revision)) {
            throw new InvalidArgumentException('Invalid expense report CSV export payload.');
        }

        return new self(
            ExpenseReportId::fromString(self::requiredString($payload, 'report_id')),
            FamilyId::fromString(self::requiredString($payload, CommandExecutionRequestPayloadKey::FAMILY_ID)),
            UserId::fromString(self::requiredString($payload, CommandExecutionRequestPayloadKey::REQUESTED_BY_USER_ID)),
            $revision,
            self::requiredString($payload, 'export_request_id'),
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function requiredString(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;
        if (!is_string($value)) {
            throw new InvalidArgumentException('Invalid expense report CSV export payload.');
        }

        return $value;
    }
}
