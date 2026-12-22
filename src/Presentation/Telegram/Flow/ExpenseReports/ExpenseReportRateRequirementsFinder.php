<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Reporting\Application\Query\GetExpenseReportRateRequirementsQuery;
use App\Reporting\Application\Result\ExpenseReportRateRequirements;
use LogicException;

final readonly class ExpenseReportRateRequirementsFinder
{
    public function __construct(private MessageBusDispatcherInterface $messageBus) {}

    public function find(ExpenseReportSession $session): ExpenseReportRateRequirements
    {
        $result = $this->messageBus->dispatchQuery(new GetExpenseReportRateRequirementsQuery(
            $session->familyId,
            $session->requestedByUserId,
            $session->reportingCurrency,
            $session->periodStart,
            $session->periodEnd,
        ));
        if (!$result instanceof ExpenseReportRateRequirements) {
            throw new LogicException('Unexpected expense report rate requirements result.');
        }

        return $result;
    }
}
