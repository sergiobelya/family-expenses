<?php

namespace App\Reporting\Application\Command;

use App\Reporting\Application\Api\ExpenseReportExportServiceInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class ExportExpenseReportHandler
{
    public function __construct(private ExpenseReportExportServiceInterface $exports) {}

    public function __invoke(ExportExpenseReportCommand $command): void
    {
        $this->exports->request(
            $command->format,
            (string) $command->reportId,
            $command->familyId,
            $command->requestedByUserId,
            $command->reportRevision,
            $command->exportRequestId,
        );
    }
}
