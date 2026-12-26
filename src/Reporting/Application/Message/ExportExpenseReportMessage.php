<?php

namespace App\Reporting\Application\Message;

use App\Core\Application\CommandExecution\CommandExecutionRequestPayloadKey;
use App\Core\Application\Message\ReportingMessageInterface;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Export\ExpenseReportExportFormat;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use InvalidArgumentException;

final readonly class ExportExpenseReportMessage implements ReportingMessageInterface
{
    public function __construct(
        public ExpenseReportExportFormat $format,
        public ExpenseReportId $reportId,
        public FamilyId $familyId,
        public UserId $requestedByUserId,
        public int $reportRevision,
        public string $exportRequestId,
    ) {
        if ($reportRevision < 1 || preg_match('/\A[a-f0-9]{32}\z/', $exportRequestId) !== 1) {
            throw new InvalidArgumentException('Invalid expense report export request.');
        }
    }

    public function idempotencyKey(): string
    {
        return self::idempotencyKeyFor($this->format, $this->reportId, $this->exportRequestId);
    }

    public static function idempotencyKeyFor(
        ExpenseReportExportFormat $format,
        ExpenseReportId $reportId,
        string $exportRequestId,
    ): string {
        return $format->commandType() . ':' . $reportId . ':' . $exportRequestId;
    }

    #[\Override]
    public function getCommandType(): string
    {
        return $this->format->commandType();
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function toPayload(): array
    {
        return [
            'format' => $this->format->value,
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
    public static function fromPayload(array $payload, ?string $commandType = null): self
    {
        $hasFormat = array_key_exists('format', $payload);
        $formatValue = $payload['format'] ?? null;
        $format = is_string($formatValue) ? ExpenseReportExportFormat::tryFrom($formatValue) : null;
        if ($format === null && !$hasFormat) {
            $format = $commandType === null
                ? ExpenseReportExportFormat::CSV
                : ExpenseReportExportFormat::tryFromCommandType($commandType);
        }
        if ($format === null || ($commandType !== null && $format->commandType() !== $commandType)) {
            throw new InvalidArgumentException('Invalid expense report export payload.');
        }

        $revision = $payload['report_revision'] ?? null;
        if (!is_int($revision)) {
            throw new InvalidArgumentException('Invalid expense report export payload.');
        }

        return new self(
            $format,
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
            throw new InvalidArgumentException('Invalid expense report export payload.');
        }

        return $value;
    }
}
