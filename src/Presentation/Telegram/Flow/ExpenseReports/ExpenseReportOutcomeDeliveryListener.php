<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Reporting\Application\Message\GenerateExpenseReportMessage;
use App\Reporting\Application\Message\ExportExpenseReportCsvMessage;
use App\Core\Application\CommandExecution\CommandExecutionOutcomeAvailable;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final readonly class ExpenseReportOutcomeDeliveryListener
{
    public function __construct(
        private ExpenseReportOutcomeDelivery $delivery,
        private ExpenseReportCsvExportDelivery $csvExportDelivery,
    ) {}

    #[AsEventListener(event: CommandExecutionOutcomeAvailable::class)]
    public function onOutcomeAvailable(CommandExecutionOutcomeAvailable $event): void
    {
        if ($event->commandType === GenerateExpenseReportMessage::TYPE) {
            $this->delivery->deliverByIdempotencyKey($event->idempotencyKey);
        } elseif ($event->commandType === ExportExpenseReportCsvMessage::TYPE) {
            $this->csvExportDelivery->deliverByIdempotencyKey($event->idempotencyKey);
        }
    }
}
