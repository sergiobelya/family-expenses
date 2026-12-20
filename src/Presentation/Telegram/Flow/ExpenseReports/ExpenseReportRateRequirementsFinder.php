<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Reporting\Application\Query\GetExpenseReportRateRequirementsQuery;
use App\Reporting\Application\Result\ExpenseReportRateRequirements;
use App\Reporting\Application\Session\ExpenseReportSession;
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
