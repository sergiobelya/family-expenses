<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Currency\Application\ReadModel\ExchangeRateReadModel;
use App\Currency\Application\RateResolution\ExchangeRateLookupRequest;
use App\Currency\Application\RateResolution\ExchangeRateResolution;
use App\Currency\Application\RateResolution\ExchangeRateResolutionRequestInterface;
use App\Currency\Application\RateResolution\ExchangeRateResolutionStatus;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Expense\Application\Draft\ExpenseConversionDraft;
use App\Expense\Application\Draft\ExpenseConversionLookupStatus;
use App\Expense\Application\Draft\ExpenseDraftStatus;
use App\Expense\Application\ExpenseConversionSnapshot;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class ExpenseConversionReviewAction
{
    public function __construct(
        private ExchangeRateResolutionRequestInterface $rateResolution,
        private ExpenseConversionReviewStateStore $stateStore,
        private LoggerInterface $logger,
    ) {}

    public function prepare(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): void
    {
        $conversion = $this->prepareConversionDraft($context, $session);
        if ($conversion === null || $this->hasFinalLookupResult($context, $session, $conversion)) {
            return;
        }

        $lookupKey = $this->lookupIdempotencyKey($session, $conversion);
        $this->beginLookupIfRequired($context, $session, $conversion, $lookupKey);
        $this->requestLookup($context, $session, $conversion, $lookupKey);
    }

    public function retryLookup(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): bool
    {
        $draft = $session->draft;
        $conversion = $draft->conversionDraft;
        if (
            $draft->status !== ExpenseDraftStatus::ACTIVE
            || $conversion === null
            || $conversion->lookupStatus !== ExpenseConversionLookupStatus::TECHNICAL_FAILURE
            || $conversion->draftRevision !== $draft->revision
            || $draft->currency === null
            || $draft->purchaseDate === null
            || !$conversion->matches(
                CurrencyCode::fromString($draft->currency),
                CurrencyCode::fromString($context->activeFamily->reportingCurrency),
                $draft->purchaseDate,
            )
            || $conversion->requestedProvider !== $context->activeFamily->defaultExchangeRateProvider
            || $conversion->requestedTimezone?->value !== $context->activeFamily->timezone
        ) {
            return false;
        }
        if (!$conversion->retryAfterTechnicalFailure($draft->revision)) {
            return false;
        }

        $draft->setSaveWithoutConversion(false);
        $draft->setConversionDraft($conversion);
        $this->stateStore->save($context, $session);

        return true;
    }

    private function prepareConversionDraft(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
    ): ?ExpenseConversionDraft {
        $draft = $session->draft;
        $purchaseDate = $draft->purchaseDate;
        if ($draft->currency === null || $purchaseDate === null) {
            $draft->setConversionDraft(null);
            return null;
        }

        $sourceCurrency = CurrencyCode::fromString($draft->currency);
        $targetCurrency = CurrencyCode::fromString($context->activeFamily->reportingCurrency);
        if ($sourceCurrency->equals($targetCurrency)) {
            $this->clearSameCurrencyConversion($context, $session);
            return null;
        }

        return $this->conversionForCurrentTuple(
            $context,
            $session,
            sourceCurrency: $sourceCurrency,
            targetCurrency: $targetCurrency,
            purchaseDate: $purchaseDate,
        );
    }

    private function clearSameCurrencyConversion(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
    ): void {
        if ($session->draft->conversionDraft === null) {
            return;
        }

        $session->draft->setConversionDraft(null);
        $this->stateStore->save($context, $session);
    }

    private function conversionForCurrentTuple(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        \DateTimeImmutable $purchaseDate,
    ): ExpenseConversionDraft {
        $draft = $session->draft;
        $provider = $context->activeFamily->defaultExchangeRateProvider;
        $timezone = Timezone::fromString($context->activeFamily->timezone);
        $existing = $draft->conversionDraft;
        if ($existing !== null && $existing->matches($sourceCurrency, $targetCurrency, $purchaseDate)) {
            $existing->refreshSettings($provider, $timezone, $draft->revision);
            return $existing;
        }

        if ($existing !== null) {
            $draft->setSaveWithoutConversion(false);
        }
        $conversion = new ExpenseConversionDraft(
            sourceCurrency: $sourceCurrency,
            targetCurrency: $targetCurrency,
            purchaseDate: $purchaseDate,
            requestedProvider: $provider,
            draftRevision: $draft->revision,
            lookupStatus: ExpenseConversionLookupStatus::NOT_REQUESTED,
            requestedTimezone: $timezone,
        );
        $draft->setConversionDraft($conversion);

        return $conversion;
    }

    private function hasFinalLookupResult(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        ExpenseConversionDraft $conversion,
    ): bool {
        $draft = $session->draft;
        if ($conversion->lookupStatus === ExpenseConversionLookupStatus::AVAILABLE && $conversion->selectedSnapshot() !== null) {
            if ($conversion->draftRevision !== $draft->revision) {
                $conversion->advanceRevision($draft->revision);
                $this->stateStore->save($context, $session);
            }
            return true;
        }

        return in_array($conversion->lookupStatus, [
            ExpenseConversionLookupStatus::UNAVAILABLE,
            ExpenseConversionLookupStatus::TECHNICAL_FAILURE,
            ExpenseConversionLookupStatus::SETTINGS_CHANGED,
        ], true)
            && $conversion->draftRevision === $draft->revision
            && $conversion->requestedProvider === $context->activeFamily->defaultExchangeRateProvider
            && $conversion->requestedTimezone?->value === $context->activeFamily->timezone;
    }

    private function lookupIdempotencyKey(ExpenseDraftSession $session, ExpenseConversionDraft $conversion): string
    {
        if (
            $conversion->lookupStatus === ExpenseConversionLookupStatus::LOOKING_UP
            && $conversion->lookupIdempotencyKey !== null
            && $conversion->draftRevision === $session->draft->revision
        ) {
            return $conversion->lookupIdempotencyKey;
        }

        return hash('sha256', implode(':', [
            $session->draft->idempotencyKey,
            (string) $session->draft->revision,
            (string) $conversion->sourceCurrency,
            (string) $conversion->targetCurrency,
            $conversion->purchaseDate->format('Y-m-d'),
            $conversion->requestedProvider ?? 'blended',
            (string) $conversion->requestedTimezone,
            (string) $conversion->lookupAttempt,
        ]));
    }

    private function beginLookupIfRequired(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        ExpenseConversionDraft $conversion,
        string $lookupKey,
    ): void {
        if ($conversion->lookupIdempotencyKey === $lookupKey) {
            return;
        }

        $conversion->beginLookup($lookupKey, $session->draft->revision, $conversion->requestedProvider);
        $session->draft->setConversionDraft($conversion);
        $this->stateStore->save($context, $session);
    }

    private function requestLookup(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        ExpenseConversionDraft $conversion,
        string $lookupKey,
    ): void {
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
                $this->applyResolution($context, $session, $lookupKey, $resolution);
            }
        } catch (Throwable $exception) {
            $this->recordLookupFailure($context, $session, $conversion, $lookupKey, $exception);
        }
    }

    private function recordLookupFailure(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        ExpenseConversionDraft $conversion,
        string $lookupKey,
        Throwable $exception,
    ): void {
        $this->logger->warning('Expense conversion rate lookup could not be queued.', [
            'family_id' => $context->activeFamily->familyId->toRfc4122(),
            'user_id' => $context->user->getId()->toRfc4122(),
            'idempotency_key_hash' => hash('sha256', $lookupKey),
            'exception' => $exception,
        ]);
        $conversion->markTechnicalFailure($session->draft->revision);
        $session->draft->setConversionDraft($conversion);
        $this->stateStore->save($context, $session);
    }

    public function applyResolution(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        string $lookupKey,
        ExchangeRateResolution $resolution,
    ): bool {
        $conversion = $this->matchingPendingLookup($context, $session, $lookupKey);
        if ($conversion === null) {
            return false;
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
            $conversion->useAutomatic($snapshot, $session->draft->revision);
        } elseif ($resolution->status === ExchangeRateResolutionStatus::UNAVAILABLE) {
            $conversion->markUnavailable($session->draft->revision);
        } elseif ($resolution->status === ExchangeRateResolutionStatus::SETTINGS_CHANGED) {
            $conversion->markSettingsChanged($session->draft->revision);
        } else {
            $conversion->markTechnicalFailure($session->draft->revision);
        }

        $session->draft->setConversionDraft($conversion);
        $this->stateStore->save($context, $session);

        return true;
    }

    public function applyTechnicalFailure(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        string $lookupKey,
    ): bool {
        $conversion = $this->matchingPendingLookup($context, $session, $lookupKey);
        if ($conversion === null) {
            return false;
        }

        $conversion->markTechnicalFailure($session->draft->revision);
        $session->draft->setConversionDraft($conversion);
        $this->stateStore->save($context, $session);

        return true;
    }

    public function setManualRate(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        ExchangeRateValue $rate,
    ): bool {
        $draft = $session->draft;
        $conversion = $draft->conversionDraft;
        if (
            $conversion === null
            || $conversion->lookupStatus === ExpenseConversionLookupStatus::SETTINGS_CHANGED
            || $draft->currency === null
            || $draft->purchaseDate === null
            || !$conversion->matches(
                CurrencyCode::fromString($draft->currency),
                CurrencyCode::fromString($context->activeFamily->reportingCurrency),
                $draft->purchaseDate,
            )
        ) {
            return false;
        }

        $snapshot = ExpenseConversionSnapshot::manual(
            $conversion->sourceCurrency,
            $conversion->targetCurrency,
            $rate,
            $conversion->purchaseDate,
        );
        $conversion->useManual($snapshot, $draft->revision);
        $draft->setSaveWithoutConversion(false);
        $draft->setConversionDraft($conversion);
        $this->stateStore->save($context, $session);

        return true;
    }

    public function selectAutomatic(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): bool
    {
        $conversion = $session->draft->conversionDraft;
        $draft = $session->draft;
        if (
            $conversion === null
            || $draft->currency === null
            || $draft->purchaseDate === null
            || !$conversion->matches(
                CurrencyCode::fromString($draft->currency),
                CurrencyCode::fromString($context->activeFamily->reportingCurrency),
                $draft->purchaseDate,
            )
            || !$conversion->selectAutomatic($draft->revision)
        ) {
            return false;
        }

        $session->draft->setConversionDraft($conversion);
        $this->stateStore->save($context, $session);

        return true;
    }

    private function matchingPendingLookup(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        string $lookupKey,
    ): ?ExpenseConversionDraft {
        $conversion = $session->draft->conversionDraft;
        if (
            $conversion === null
            || $conversion->lookupIdempotencyKey === null
            || !hash_equals($conversion->lookupIdempotencyKey, $lookupKey)
            || $conversion->draftRevision !== $session->draft->revision
            || $session->draft->currency === null
            || $session->draft->purchaseDate === null
            || !$conversion->matches(
                CurrencyCode::fromString($session->draft->currency),
                CurrencyCode::fromString($context->activeFamily->reportingCurrency),
                $session->draft->purchaseDate,
            )
            || $conversion->requestedProvider !== $context->activeFamily->defaultExchangeRateProvider
            || $conversion->requestedTimezone?->value !== $context->activeFamily->timezone
        ) {
            return null;
        }

        return $conversion;
    }

}
