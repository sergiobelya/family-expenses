<?php

namespace App\Currency\Application\Provider;

use App\Core\Domain\ValueObject\CurrencyCode;
use DateTimeImmutable;

interface ExchangeRateProviderInterface
{
    /**
     * A null date requests the latest rate; a null provider requests the blended feed.
     * A null result means the provider confirmed that no rate exists.
     */
    public function fetchRate(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        ?DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
    ): ?ExchangeRateQuote;
}
