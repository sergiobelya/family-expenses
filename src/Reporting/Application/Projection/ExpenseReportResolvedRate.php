<?php

namespace App\Reporting\Application\Projection;

use App\Currency\Application\Api\ExchangeRateReadModel;
use App\Reporting\Domain\ValueObject\ReportRateBasis;

final readonly class ExpenseReportResolvedRate
{
    public function __construct(
        public ExchangeRateReadModel $rate,
        public ?string $requestedProvider,
        public bool $providerFallbackUsed,
        public ReportRateBasis $basis,
    ) {}
}
