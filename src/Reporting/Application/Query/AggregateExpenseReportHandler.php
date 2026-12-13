<?php

namespace App\Reporting\Application\Query;

use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Domain\Repository\FamilyMembershipInterface;
use App\Reporting\Application\Exception\InvalidExpenseReportPeriodException;
use App\Reporting\Application\Result\ExpenseReportAggregate;
use App\Reporting\Application\Service\ExpenseReportAggregator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class AggregateExpenseReportHandler
{
    public function __construct(
        private ExpenseReportReadRepositoryInterface $readRepository,
        private ExpenseReportAggregator $aggregator,
        private FamilyMembershipInterface $familyMembership,
    ) {}

    public function __invoke(AggregateExpenseReportQuery $query): ExpenseReportAggregate
    {
        if (!$this->familyMembership->isMember($query->familyId, $query->requestedByUserId)) {
            throw NotFamilyMemberException::forFamily(
                (string) $query->familyId,
                (string) $query->requestedByUserId,
            );
        }
        if ($query->periodStart->format('Y-m-d') > $query->periodEnd->format('Y-m-d')) {
            throw new InvalidExpenseReportPeriodException();
        }

        $expenses = $this->readRepository->findExpenses(
            $query->familyId,
            $query->reportingCurrency,
            $query->periodStart,
            $query->periodEnd,
        );

        return $this->aggregator->aggregate($query, $expenses);
    }
}
