<?php

namespace App\Reporting\Application\Message;

use App\Core\Application\Message\AsyncCommandHandlerInterface;
use App\Reporting\Application\Export\ExpenseReportExportFormat;
use App\Reporting\Domain\Entity\ExpenseReport;
use App\Reporting\Domain\Repository\ExpenseReportRepositoryInterface;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use InvalidArgumentException;

final readonly class ExportExpenseReportHandler implements AsyncCommandHandlerInterface
{
    public function __construct(
        private ExpenseReportRepositoryInterface $reports,
    ) {}

    #[\Override]
    public function supports(string $commandType): bool
    {
        return ExpenseReportExportFormat::tryFromCommandType($commandType) !== null;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    #[\Override]
    public function prepare(array $payload, string $idempotencyKey): array
    {
        $commandType = explode(':', $idempotencyKey, 2)[0];
        $message = ExportExpenseReportMessage::fromPayload($payload, $commandType);
        if ($message->idempotencyKey() !== $idempotencyKey) {
            throw new InvalidArgumentException('Expense report export idempotency key does not match the command.');
        }

        $report = $this->reports->find($message->familyId, $message->requestedByUserId, $message->reportId);
        if (!$this->isCurrentReport($message, $report)) {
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
            throw new InvalidArgumentException('Invalid prepared expense report export.');
        }

        $commandType = explode(':', $idempotencyKey, 2)[0];
        $message = ExportExpenseReportMessage::fromPayload($request, $commandType);
        if ($message->idempotencyKey() !== $idempotencyKey) {
            throw new InvalidArgumentException('Expense report export idempotency key does not match the command.');
        }

        $report = $this->reports->find($message->familyId, $message->requestedByUserId, $message->reportId);
        if ($status !== 'ready' || !$this->isCurrentReport($message, $report)) {
            return ['status' => 'report_changed'];
        }

        return ['status' => 'ready'];
    }

    private function isCurrentReport(ExportExpenseReportMessage $message, ?ExpenseReport $report): bool
    {
        return $report !== null
            && $report->getStatus() === ExpenseReportStatus::GENERATED
            && $report->getRevision() === $message->reportRevision
            && $report->getResult() !== null;
    }
}
