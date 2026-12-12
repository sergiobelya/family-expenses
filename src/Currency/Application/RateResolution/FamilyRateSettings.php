<?php

namespace App\Currency\Application\RateResolution;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;

final readonly class FamilyRateSettings
{
    public function __construct(
        public CurrencyCode $reportingCurrency,
        public Timezone $timezone,
        public ?string $providerId,
    ) {}
}
