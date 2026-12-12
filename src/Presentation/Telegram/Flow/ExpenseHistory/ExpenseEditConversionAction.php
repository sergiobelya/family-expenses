<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Core\Domain\ValueObject\Timezone;
use App\Currency\Application\ReadModel\ExchangeRateReadModel;
use App\Currency\Application\RateResolution\ExchangeRateLookupRequest;
use App\Currency\Application\RateResolution\ExchangeRateResolution;
use App\Currency\Application\RateResolution\ExchangeRateResolutionRequestInterface;
use App\Currency\Application\RateResolution\ExchangeRateResolutionStatus;
use App\Expense\Application\Draft\ExpenseConversionDraft;
use App\Expense\Application\Draft\ExpenseConversionLookupStatus;
use App\Expense\Application\ExpenseConversionSnapshot;
use App\Expense\Domain\ValueObject\ExpenseConversionRateType;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class ExpenseEditConversionAction
{
    public function __construct(
        private ExchangeRateResolutionRequestInterface $rateResolution,
        private LoggerInterface $logger,
    ) {}

    public function prepare(TelegramFamilyMemberContext $context, ExpenseEditSession $session): ExpenseEditSession
    {
        $reportingCurrency = CurrencyCode::fromString($context->activeFamily->reportingCurrency);
        $timezone = Timezone::fromString($context->activeFamily->timezone);
        if ($session->familySettingsChanged(
            $reportingCurrency,
            $context->activeFamily->defaultExchangeRateProvider,
            $timezone,
        )) {
            $session = $session->withFamilySettings(
                $reportingCurrency,
                $context->activeFamily->defaultExchangeRateProvider,
                $timezone,
            );
        }
        $source = CurrencyCode::fromString($session->currency);
        $target = $reportingCurrency;
        if ($source->equals($target)) {
            return $session->withoutConversionChoice();
        }

        $conversion = $this->conversionForCurrentTuple($context, $session, $source, $target);
        if ($conversion !== $session->conversionDraft) {
            $session = $session->withConversionDraft($conversion);
        }
        $conversion->refreshSettings(
            $context->activeFamily->defaultExchangeRateProvider,
            $timezone,
            $session->revision,
        );
        if ($this->hasFinalResult($context, $session, $conversion)) {
            return $session;
        }

        return $this->requestLookup($context, $session, $conversion);
    }

    public function retry(TelegramFamilyMemberContext $context, ExpenseEditSession $session): ?ExpenseEditSession
    {
        $conversion = $session->conversionDraft;
        if ($conversion === null || !$conversion->retryAfterTechnicalFailure($session->revision)) {
            return null;
        }

        return $this->prepare($context, $session->withConversionDraft($conversion));
    }

    public function useManualRate(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        ExchangeRateValue $rate,
    ): ?ExpenseEditSession {
        $conversion = $this->matchingConversion($context, $session);
        if ($conversion === null) {
            return null;
        }

        $snapshot = ExpenseConversionSnapshot::manual(
            $conversion->sourceCurrency,
            $conversion->targetCurrency,
            $rate,
            $conversion->purchaseDate,
        );
        $conversion->useManual($snapshot, $session->revision);

        return $session->withConversionDraft($conversion);
    }

    public function useAutomatic(TelegramFamilyMemberContext $context, ExpenseEditSession $session): ?ExpenseEditSession
    {
        $conversion = $this->matchingConversion($context, $session);
        if ($conversion === null || !$conversion->selectAutomatic($session->revision)) {
            return null;
        }

        return $session->withConversionDraft($conversion);
    }

    public function saveWithoutConversion(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
    ): ?ExpenseEditSession {
        $conversion = $this->matchingConversion($context, $session);
        if ($conversion === null || !in_array($conversion->lookupStatus, [
            ExpenseConversionLookupStatus::UNAVAILABLE,
            ExpenseConversionLookupStatus::TECHNICAL_FAILURE,
        ], true)) {
            return null;
        }

        return $session->withSaveWithoutConversion(true);
    }


    private function conversionForCurrentTuple(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        CurrencyCode $source,
        CurrencyCode $target,
    ): ExpenseConversionDraft {
        $existing = $session->conversionDraft;
        if ($existing !== null && $existing->matches($source, $target, $session->purchaseDate)) {
            return $existing;
        }

        $prior = $session->previousConversion;
        if (
            !$session->conversionInvalidated
            && $prior !== null
            && $prior->sourceCurrency->equals($source)
            && $prior->targetCurrency->equals($target)
            && $prior->requestedRateDate->format('Y-m-d') === $session->purchaseDate->format('Y-m-d')
        ) {
            return $this->reusableConversion($context, $session, $prior);
        }

        return $this->newConversion($context, $session, $source, $target);
    }

    private function reusableConversion(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        ExpenseConversionSnapshot $snapshot,
    ): ExpenseConversionDraft {
        $automatic = $snapshot->rateType === ExpenseConversionRateType::AUTOMATIC ? $snapshot : null;
        $manual = $snapshot->rateType === ExpenseConversionRateType::MANUAL ? $snapshot : null;

        return new ExpenseConversionDraft(
            sourceCurrency: $snapshot->sourceCurrency,
            targetCurrency: $snapshot->targetCurrency,
            purchaseDate: $session->purchaseDate,
            requestedProvider: $context->activeFamily->defaultExchangeRateProvider,
            draftRevision: $session->revision,
            lookupStatus: ExpenseConversionLookupStatus::AVAILABLE,
            automaticSnapshot: $automatic,
            manualSnapshot: $manual,
            selectedRateType: $snapshot->rateType,
            requestedTimezone: Timezone::fromString($context->activeFamily->timezone),
        );
    }

    private function newConversion(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        CurrencyCode $source,
        CurrencyCode $target,
    ): ExpenseConversionDraft {
        return new ExpenseConversionDraft(
            sourceCurrency: $source,
            targetCurrency: $target,
            purchaseDate: $session->purchaseDate,
            requestedProvider: $context->activeFamily->defaultExchangeRateProvider,
            draftRevision: $session->revision,
            lookupStatus: ExpenseConversionLookupStatus::NOT_REQUESTED,
            requestedTimezone: Timezone::fromString($context->activeFamily->timezone),
        );
    }

    private function hasFinalResult(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        ExpenseConversionDraft $conversion,
    ): bool {
        if ($conversion->lookupStatus === ExpenseConversionLookupStatus::AVAILABLE && $conversion->selectedSnapshot() !== null) {
            return true;
        }

        return in_array($conversion->lookupStatus, [
            ExpenseConversionLookupStatus::UNAVAILABLE,
            ExpenseConversionLookupStatus::TECHNICAL_FAILURE,
            ExpenseConversionLookupStatus::SETTINGS_CHANGED,
        ], true)
            && $conversion->draftRevision === $session->revision
            && $conversion->requestedProvider === $context->activeFamily->defaultExchangeRateProvider
            && $conversion->requestedTimezone?->value === $context->activeFamily->timezone;
    }

    private function requestLookup(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        ExpenseConversionDraft $conversion,
    ): ExpenseEditSession {
        $lookupKey = $this->lookupKey($session, $conversion);
        if ($conversion->lookupIdempotencyKey !== $lookupKey) {
            $conversion->beginLookup(
                $lookupKey,
                $session->revision,
                $context->activeFamily->defaultExchangeRateProvider,
            );
            $session = $session->withConversionDraft($conversion);
        }

        try {
            $resolution = $this->rateResolution->request(new ExchangeRateLookupRequest(
                familyId: $context->activeFamily->familyId,
                requestedByUserId: $context->user->getId(),
                sourceCurrency: $conversion->sourceCurrency,
                targetCurrency: $conversion->targetCurrency,
                requestedRateDate: $conversion->purchaseDate,
                idempotencyKey: $lookupKey,
            ));
            if ($resolution->status !== ExchangeRateResolutionStatus::QUEUED) {
                return $this->applyResolution($context, $session, $conversion, $lookupKey, $resolution);
            }
        } catch (Throwable $exception) {
            $this->logger->warning('Expense edit rate lookup could not be completed.', [
                'family_id' => $context->activeFamily->familyId->toRfc4122(),
                'user_id' => $context->user->getId()->toRfc4122(),
                'expense_id' => $session->expenseId->toRfc4122(),
                'exception' => $exception,
            ]);
            $conversion->markTechnicalFailure($session->revision);
            return $session->withConversionDraft($conversion);
        }

        return $session;
    }

    private function applyResolution(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        ExpenseConversionDraft $conversion,
        string $lookupKey,
        ExchangeRateResolution $resolution,
    ): ExpenseEditSession {
        if ($conversion->lookupIdempotencyKey !== $lookupKey || $conversion->draftRevision !== $session->revision) {
            return $session;
        }

        $rate = ExchangeRateReadModel::fromResolution($resolution);
        if ($resolution->status === ExchangeRateResolutionStatus::RATE_FOUND && $rate !== null) {
            $today = new \DateTimeImmutable('today', new \DateTimeZone($context->activeFamily->timezone));
            $snapshot = ExpenseConversionSnapshot::automatic(
                rate: $rate,
                requestedRateDate: $conversion->purchaseDate,
                requestedProvider: $conversion->requestedProvider,
                providerFallbackUsed: $resolution->providerFallbackUsed,
                persistedRate: $rate->requestedRateDate->format('Y-m-d') < $today->format('Y-m-d'),
            );
            $conversion->useAutomatic($snapshot, $session->revision);
        } elseif ($resolution->status === ExchangeRateResolutionStatus::UNAVAILABLE) {
            $conversion->markUnavailable($session->revision);
        } elseif ($resolution->status === ExchangeRateResolutionStatus::SETTINGS_CHANGED) {
            $conversion->markSettingsChanged($session->revision);
        } else {
            $conversion->markTechnicalFailure($session->revision);
        }

        return $session->withConversionDraft($conversion);
    }

    private function matchingConversion(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
    ): ?ExpenseConversionDraft {
        $conversion = $session->conversionDraft;
        if (
            $conversion === null
            || !$conversion->matches(
                CurrencyCode::fromString($session->currency),
                CurrencyCode::fromString($context->activeFamily->reportingCurrency),
                $session->purchaseDate,
            )
        ) {
            return null;
        }

        return $conversion;
    }

    private function lookupKey(ExpenseEditSession $session, ExpenseConversionDraft $conversion): string
    {
        if ($conversion->lookupStatus === ExpenseConversionLookupStatus::LOOKING_UP
            && $conversion->lookupIdempotencyKey !== null
        ) {
            return $conversion->lookupIdempotencyKey;
        }

        return hash('sha256', implode(':', [
            'expense-edit',
            $session->token,
            (string) $session->revision,
            (string) $conversion->sourceCurrency,
            (string) $conversion->targetCurrency,
            $conversion->purchaseDate->format('Y-m-d'),
            $conversion->requestedProvider,
            (string) $conversion->requestedTimezone,
            (string) $conversion->lookupAttempt,
        ]));
    }
}
