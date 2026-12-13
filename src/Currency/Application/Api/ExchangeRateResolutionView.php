<?php

namespace App\Currency\Application\Api;

final readonly class ExchangeRateResolutionView
{
    public function __construct(
        public ExchangeRateReadModel $rate,
        public bool $providerFallbackUsed,
    ) {}
}
