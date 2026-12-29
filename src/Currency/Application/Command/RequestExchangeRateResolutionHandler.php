<?php

namespace App\Currency\Application\Command;

use App\Currency\Application\RateResolution\ExchangeRateResolution;
use App\Currency\Application\RateResolution\ExchangeRateResolutionRequestInterface;
use App\Currency\Application\RateResolution\ExchangeRateLookupRequest;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RequestExchangeRateResolutionHandler
{
    public function __construct(private ExchangeRateResolutionRequestInterface $resolution) {}

    public function __invoke(RequestExchangeRateResolutionCommand $command): ExchangeRateResolution
    {
        return $this->resolution->request(new ExchangeRateLookupRequest(
            familyId: $command->familyId,
            requestedByUserId: $command->requestedByUserId,
            sourceCurrency: $command->sourceCurrency,
            targetCurrency: $command->targetCurrency,
            requestedRateDate: $command->requestedRateDate,
            idempotencyKey: $command->idempotencyKey,
        ));
    }
}
