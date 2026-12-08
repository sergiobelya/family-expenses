<?php

namespace App\Currency\Application\RateResolution;

interface ExchangeRateResolutionRequestInterface
{
    public function request(ExchangeRateLookupRequest $request): ExchangeRateResolution;
}
