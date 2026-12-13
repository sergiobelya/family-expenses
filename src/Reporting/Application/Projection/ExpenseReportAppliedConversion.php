<?php

namespace App\Reporting\Application\Projection;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Reporting\Domain\ValueObject\ReportRateBasis;
use DateTimeImmutable;

final readonly class ExpenseReportAppliedConversion
{
    /**
     * @param numeric-string $convertedAmountMinorUnits
     * @param numeric-string $rateUsed
     */
    public function __construct(
        public CurrencyCode $sourceCurrency,
        public CurrencyCode $targetCurrency,
        public string $convertedAmountMinorUnits,
        public string $rateUsed,
        public ?DateTimeImmutable $rateDate,
        public ?string $provider,
        public ?string $requestedProvider,
        public bool $providerFallbackUsed,
        public ReportRateBasis $basis,
        public string $rateType,
    ) {}
}
