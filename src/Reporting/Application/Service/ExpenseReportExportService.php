<?php

namespace App\Reporting\Application\Service;

use App\Core\Application\Message\AsyncCommandQueueInterface;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Api\ExpenseReportExportServiceInterface;
use App\Reporting\Application\Api\ExpenseReportServiceInterface;
use App\Reporting\Application\Exception\ExpenseReportConflictException;
use App\Reporting\Application\Export\ExpenseReportExportFormat;
use App\Reporting\Application\Message\ExportExpenseReportMessage;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;

final readonly class ExpenseReportExportService implements ExpenseReportExportServiceInterface
{
    public function __construct(
        private ExpenseReportServiceInterface $reports,
        private AsyncCommandQueueInterface $commandQueue,
    ) {}

    #[\Override]
    public function request(
        ExpenseReportExportFormat $format,
        string $reportId,
        FamilyId $familyId,
        UserId $requestedByUserId,
        int $reportRevision,
        string $exportRequestId,
    ): void {
        $id = ExpenseReportId::fromString($reportId);
        $report = $this->reports->find($reportId, $familyId, $requestedByUserId);
        if (
            $report === null
            || $report->status !== ExpenseReportStatus::GENERATED
            || $report->revision !== $reportRevision
            || $report->result === null
        ) {
            throw ExpenseReportConflictException::changed();
        }

        $message = new ExportExpenseReportMessage(
            $format,
            $id,
            $familyId,
            $requestedByUserId,
            $reportRevision,
            $exportRequestId,
        );
        $this->commandQueue->enqueueReporting($message, $message->idempotencyKey());
    }
}
