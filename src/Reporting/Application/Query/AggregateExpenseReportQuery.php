<?php

namespace App\Reporting\Application\Query;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;

final readonly class AggregateExpenseReportQuery
{
    public function __construct(
        public FamilyId $familyId,
        public UserId $requestedByUserId,
        public CurrencyCode $reportingCurrency,
        public DateTimeImmutable $periodStart,
        public DateTimeImmutable $periodEnd,
        public ReportTimeGrouping $timeGrouping,
        public bool $groupByStore = false,
        public bool $groupByCategory = false,
    ) {}
}
