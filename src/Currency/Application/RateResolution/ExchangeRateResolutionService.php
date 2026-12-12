<?php

namespace App\Currency\Application\RateResolution;

use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\Message\AsyncCommandQueueInterface;
use App\Core\Domain\Exception\NotFamilyMemberException;
use LogicException;

final readonly class ExchangeRateResolutionService implements ExchangeRateResolutionRequestInterface
{
    public function __construct(
        private FamilyRateSettingsProviderInterface $familyRateSettingsProvider,
        private ExchangeRateResolver $resolver,
        private AsyncCommandQueueInterface $commandQueue,
    ) {}

    #[\Override]
    public function request(ExchangeRateLookupRequest $request): ExchangeRateResolution
    {
        $family = $this->authorizedFamily($request);
        if (!$request->targetCurrency->equals($family->reportingCurrency)) {
            return ExchangeRateResolution::settingsChanged($request->requestedRateDate);
        }

        $requestedProvider = $family->providerId;
        $resolution = $this->resolver->resolve(
            $request->sourceCurrency,
            $request->targetCurrency,
            $request->requestedRateDate,
            $requestedProvider,
            $family->timezone,
            false,
        );
        if ($resolution->status !== ExchangeRateResolutionStatus::CACHE_MISS) {
            return $resolution;
        }

        return $this->enqueue($request, $family, $requestedProvider);
    }

    private function authorizedFamily(ExchangeRateLookupRequest $request): FamilyRateSettings
    {
        return $this->familyRateSettingsProvider->findForUser($request->familyId, $request->requestedByUserId)
            ?? throw NotFamilyMemberException::forFamily(
                (string) $request->familyId,
                (string) $request->requestedByUserId,
            );
    }

    private function enqueue(
        ExchangeRateLookupRequest $request,
        FamilyRateSettings $family,
        ?string $requestedProvider,
    ): ExchangeRateResolution {
        $message = new ResolveExchangeRateMessage(
            $request->familyId,
            $request->requestedByUserId,
            $request->sourceCurrency,
            $request->targetCurrency,
            $request->requestedRateDate,
            $requestedProvider,
            $family->timezone,
        );
        $execution = $this->commandQueue->enqueueInteractive($message, $request->idempotencyKey);

        if ($execution->status === CommandExecutionStatus::SUCCEEDED) {
            return ExchangeRateResolution::fromOutcomePayload(
                $execution->outcomePayload ?? throw new LogicException('Succeeded rate lookup has no outcome.'),
            );
        }
        if ($execution->status === CommandExecutionStatus::FAILED) {
            return ExchangeRateResolution::failed($request->requestedRateDate, $execution);
        }

        return ExchangeRateResolution::queued($request->requestedRateDate, $execution);
    }
}
