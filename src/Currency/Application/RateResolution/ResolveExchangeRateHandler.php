<?php

namespace App\Currency\Application\RateResolution;

use App\Core\Application\Message\AsyncCommandHandlerInterface;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use InvalidArgumentException;

final readonly class ResolveExchangeRateHandler implements AsyncCommandHandlerInterface
{
    public function __construct(
        private FamilyRepositoryInterface $familyRepository,
        private FamilyMemberRepositoryInterface $familyMemberRepository,
        private ExchangeRateResolver $resolver,
    ) {}

    #[\Override]
    public function supports(string $commandType): bool
    {
        return $commandType === ResolveExchangeRateMessage::TYPE;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    #[\Override]
    public function prepare(array $payload, string $idempotencyKey): array
    {
        $message = ResolveExchangeRateMessage::fromPayload($payload);
        $contextStatus = $this->currentContextStatus($message);
        if ($contextStatus === ExchangeRateResolutionStatus::ACCESS_REVOKED) {
            $resolution = ExchangeRateResolution::accessRevoked($message->requestedRateDate);
        } elseif ($contextStatus === ExchangeRateResolutionStatus::SETTINGS_CHANGED) {
            $resolution = ExchangeRateResolution::settingsChanged($message->requestedRateDate);
        } else {
            $resolution = $this->resolver->resolve(
                $message->sourceCurrency,
                $message->targetCurrency,
                $message->requestedRateDate,
                $message->requestedProvider,
                $message->familyTimezone,
                true,
            );
        }

        return [
            'request' => $message->toPayload(),
            'outcome' => $resolution->toOutcomePayload(),
        ];
    }

    /**
     * @param array<string, mixed> $preparedData
     * @return array<string, mixed>
     */
    #[\Override]
    public function commit(array $preparedData, string $idempotencyKey): array
    {
        $request = $preparedData['request'] ?? null;
        $outcome = $preparedData['outcome'] ?? null;
        if (!is_array($request) || !is_array($outcome)) {
            throw new InvalidArgumentException('Invalid prepared exchange-rate command data.');
        }

        $message = ResolveExchangeRateMessage::fromPayload($request);
        $resolution = ExchangeRateResolution::fromOutcomePayload($outcome);
        $contextStatus = $this->currentContextStatus($message);
        if ($contextStatus === ExchangeRateResolutionStatus::ACCESS_REVOKED) {
            return ExchangeRateResolution::accessRevoked($message->requestedRateDate)->toOutcomePayload();
        }
        if ($contextStatus === ExchangeRateResolutionStatus::SETTINGS_CHANGED) {
            return ExchangeRateResolution::settingsChanged($message->requestedRateDate)->toOutcomePayload();
        }

        return $resolution->toOutcomePayload();
    }

    private function currentContextStatus(ResolveExchangeRateMessage $message): ?ExchangeRateResolutionStatus
    {
        if (!$this->familyMemberRepository->isMember($message->familyId, $message->requestedByUserId)) {
            return ExchangeRateResolutionStatus::ACCESS_REVOKED;
        }

        $family = $this->familyRepository->findById($message->familyId);
        if ($family === null) {
            return ExchangeRateResolutionStatus::ACCESS_REVOKED;
        }

        return $this->settingsMatch($family, $message)
            ? null
            : ExchangeRateResolutionStatus::SETTINGS_CHANGED;
    }

    private function settingsMatch(Family $family, ResolveExchangeRateMessage $message): bool
    {
        return $family->getDefaultExchangeRateProvider()?->id === $message->requestedProvider
            && $family->getTimezone()->equals($message->familyTimezone)
            && $family->getReportingCurrency()->equals($message->targetCurrency);
    }
}
