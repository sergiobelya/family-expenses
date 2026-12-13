<?php

namespace App\Reporting\Application\Query;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use DateTimeImmutable;

final readonly class GetExpenseReportRateRequirementsQuery
{
    public function __construct(
        public FamilyId $familyId,
        public UserId $requestedByUserId,
        public CurrencyCode $reportingCurrency,
        public DateTimeImmutable $periodStart,
        public DateTimeImmutable $periodEnd,
    ) {}
}
