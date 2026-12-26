<?php

namespace App\Reporting\Application\Message;

use App\Core\Application\Message\AsyncCommandHandlerInterface;
use App\Reporting\Domain\Repository\ExpenseReportRepositoryInterface;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use InvalidArgumentException;

final readonly class ExportExpenseReportCsvHandler implements AsyncCommandHandlerInterface
{
    public function __construct(
        private ExpenseReportRepositoryInterface $reports,
    ) {}

    #[\Override]
    public function supports(string $commandType): bool
    {
        return $commandType === ExportExpenseReportCsvMessage::TYPE;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    #[\Override]
    public function prepare(array $payload, string $idempotencyKey): array
    {
        $message = ExportExpenseReportCsvMessage::fromPayload($payload);
        if ($message->idempotencyKey() !== $idempotencyKey) {
            throw new InvalidArgumentException('Expense report CSV export idempotency key does not match the command.');
        }

        $report = $this->reports->find($message->familyId, $message->requestedByUserId, $message->reportId);
        if (
            $report === null
            || $report->getStatus() !== ExpenseReportStatus::GENERATED
            || $report->getRevision() !== $message->reportRevision
            || $report->getResult() === null
        ) {
            return ['request' => $message->toPayload(), 'status' => 'report_changed'];
        }

        return ['request' => $message->toPayload(), 'status' => 'ready'];
    }

    /**
     * @param array<string, mixed> $preparedData
     * @return array<string, mixed>
     */
    #[\Override]
    public function commit(array $preparedData, string $idempotencyKey): array
    {
        $request = $preparedData['request'] ?? null;
        $status = $preparedData['status'] ?? null;
        if (!is_array($request) || !is_string($status)) {
            throw new InvalidArgumentException('Invalid prepared expense report CSV export.');
        }

        $message = ExportExpenseReportCsvMessage::fromPayload($request);
        if ($message->idempotencyKey() !== $idempotencyKey) {
            throw new InvalidArgumentException('Expense report CSV export idempotency key does not match the command.');
        }

        $report = $this->reports->find($message->familyId, $message->requestedByUserId, $message->reportId);
        if (
            $status !== 'ready'
            || $report === null
            || $report->getStatus() !== ExpenseReportStatus::GENERATED
            || $report->getRevision() !== $message->reportRevision
        ) {
            return ['status' => 'report_changed'];
        }

        return ['status' => 'ready'];
    }
}
