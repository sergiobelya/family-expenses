<?php

namespace App\Family\Application\Api;

final readonly class ExpenseWriteSettingsView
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
