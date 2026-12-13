<?php

namespace App\Currency\Infrastructure\Api;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Currency\Application\Api\ExchangeRateResolutionView;
use App\Currency\Application\Api\ExchangeRateResolverInterface;
use App\Currency\Application\RateResolution\ExchangeRateResolutionStatus;
use App\Currency\Application\RateResolution\ExchangeRateResolverInterface as InternalExchangeRateResolverInterface;
use App\Currency\Application\Api\ExchangeRateReadModel;
use DateTimeImmutable;
use LogicException;

final readonly class CurrencyExchangeRateResolver implements ExchangeRateResolverInterface
{
    public function __construct(private InternalExchangeRateResolverInterface $resolver) {}

    #[\Override]
    public function resolve(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedRateDate,
        ?string $requestedProvider,
        Timezone $familyTimezone,
    ): ?ExchangeRateResolutionView {
        $resolution = $this->resolver->resolve(
            $sourceCurrency,
            $targetCurrency,
            $requestedRateDate,
            $requestedProvider,
            $familyTimezone,
            true,
        );
        if ($resolution->status === ExchangeRateResolutionStatus::UNAVAILABLE) {
            return null;
        }
        if ($resolution->status !== ExchangeRateResolutionStatus::RATE_FOUND || $resolution->rate === null) {
            throw new LogicException('Resolved exchange rate has no rate data.');
        }

        return new ExchangeRateResolutionView(
            ExchangeRateReadModel::fromExchangeRate($resolution->rate),
            $resolution->providerFallbackUsed,
        );
    }
}
