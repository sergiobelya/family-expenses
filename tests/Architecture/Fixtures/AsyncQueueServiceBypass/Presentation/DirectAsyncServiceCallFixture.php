<?php

namespace App\Presentation\Fixture;

use App\Currency\Application\RateResolution\ExchangeRateLookupRequest;
use App\Currency\Application\RateResolution\ExchangeRateResolutionRequestInterface;

final readonly class DirectAsyncServiceCallFixture
{
    public function __construct(private ExchangeRateResolutionRequestInterface $resolution) {}

    public function request(ExchangeRateLookupRequest $request): void
    {
        $this->resolution->request($request);
    }
}
