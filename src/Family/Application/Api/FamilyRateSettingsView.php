<?php

namespace App\Family\Application\Api;

final readonly class FamilyRateSettingsView
{
    /**
     * @param non-empty-string $timezone
     */
    public function __construct(
        public string $reportingCurrency,
        public string $timezone,
        public ?string $defaultExchangeRateProvider,
    ) {}
}
