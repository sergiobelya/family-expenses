<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Reporting\Application\Message\GenerateExpenseReportMessage;
use App\Core\Application\CommandExecution\CommandExecutionOutcomeAvailable;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final readonly class ExpenseReportOutcomeDeliveryListener
{
    public function __construct(private ExpenseReportOutcomeDelivery $delivery) {}

    #[AsEventListener(event: CommandExecutionOutcomeAvailable::class)]
    public function onOutcomeAvailable(CommandExecutionOutcomeAvailable $event): void
    {
        if ($event->commandType === GenerateExpenseReportMessage::TYPE) {
            $this->delivery->deliverByIdempotencyKey($event->idempotencyKey);
        }
    }
}
