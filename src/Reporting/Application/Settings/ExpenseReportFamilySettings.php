<?php

namespace App\Reporting\Application\Settings;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;

final readonly class ExpenseReportFamilySettings
{
    public function __construct(
        public CurrencyCode $reportingCurrency,
        public Timezone $timezone,
        public ?string $providerId,
    ) {}
}
