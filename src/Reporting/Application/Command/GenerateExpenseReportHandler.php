<?php

namespace App\Reporting\Application\Command;

use App\Reporting\Application\Api\ExpenseReportGenerationServiceInterface;
use App\Reporting\Application\Result\ExpenseReportView;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class GenerateExpenseReportHandler
{
    public function __construct(private ExpenseReportGenerationServiceInterface $generation) {}

    public function __invoke(GenerateExpenseReportCommand $command): ExpenseReportView
    {
        return $this->generation->generate(
            $command->reportId,
            $command->familyId,
            $command->requestedByUserId,
            $command->expectedRevision,
            $command->retry,
        );
    }
}
