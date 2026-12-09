<?php

namespace App\Currency\Application\RateResolution;

use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\Message\AsyncCommandQueueInterface;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Exception\FamilyNotFoundException;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use LogicException;

final readonly class ExchangeRateResolutionService implements ExchangeRateResolutionRequestInterface
{
    public function __construct(
        private FamilyRepositoryInterface $familyRepository,
        private FamilyMemberRepositoryInterface $familyMemberRepository,
        private ExchangeRateResolver $resolver,
        private AsyncCommandQueueInterface $commandQueue,
    ) {}

    #[\Override]
    public function request(ExchangeRateLookupRequest $request): ExchangeRateResolution
    {
        $family = $this->authorizedFamily($request);
        if (!$request->targetCurrency->equals($family->getReportingCurrency())) {
            return ExchangeRateResolution::settingsChanged($request->requestedRateDate);
        }

        $requestedProvider = $family->getDefaultExchangeRateProvider()?->id;
        $resolution = $this->resolver->resolve(
            $request->sourceCurrency,
            $request->targetCurrency,
            $request->requestedRateDate,
            $requestedProvider,
            $family->getTimezone(),
            false,
        );
        if ($resolution->status !== ExchangeRateResolutionStatus::CACHE_MISS) {
            return $resolution;
        }

        return $this->enqueue($request, $family, $requestedProvider);
    }

    private function authorizedFamily(ExchangeRateLookupRequest $request): Family
    {
        if (!$this->familyMemberRepository->isMember($request->familyId, $request->requestedByUserId)) {
            throw NotFamilyMemberException::forFamily(
                (string) $request->familyId,
                (string) $request->requestedByUserId,
            );
        }

        return $this->familyRepository->findById($request->familyId)
            ?? throw FamilyNotFoundException::withId((string) $request->familyId);
    }

    private function enqueue(
        ExchangeRateLookupRequest $request,
        Family $family,
        ?string $requestedProvider,
    ): ExchangeRateResolution {
        $message = new ResolveExchangeRateMessage(
            $request->familyId,
            $request->requestedByUserId,
            $request->sourceCurrency,
            $request->targetCurrency,
            $request->requestedRateDate,
            $requestedProvider,
            $family->getTimezone(),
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
