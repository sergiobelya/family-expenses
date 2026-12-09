<?php

namespace App\Expense\Application\Draft;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Expense\Application\ExpenseConversionSnapshot;
use App\Expense\Domain\ValueObject\ExpenseConversionRateType;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class ExpenseConversionDraft
{
    public function __construct(
        public CurrencyCode $sourceCurrency,
        public CurrencyCode $targetCurrency,
        public DateTimeImmutable $purchaseDate,
        public ?string $requestedProvider,
        public int $draftRevision,
        public ExpenseConversionLookupStatus $lookupStatus,
        public ?string $lookupIdempotencyKey = null,
        public ?ExpenseConversionSnapshot $automaticSnapshot = null,
        public ?ExpenseConversionSnapshot $manualSnapshot = null,
        public ?ExpenseConversionRateType $selectedRateType = null,
        public ?Timezone $requestedTimezone = null,
        public int $lookupAttempt = 0,
    ) {
        if ($sourceCurrency->equals($targetCurrency) || $draftRevision < 0 || $lookupAttempt < 0) {
            throw new InvalidArgumentException('Invalid expense conversion draft.');
        }
        foreach ([$automaticSnapshot, $manualSnapshot] as $snapshot) {
            if ($snapshot !== null && (
                !$sourceCurrency->equals($snapshot->sourceCurrency)
                || !$targetCurrency->equals($snapshot->targetCurrency)
                || $purchaseDate->format('Y-m-d') !== $snapshot->requestedRateDate->format('Y-m-d')
            )) {
                throw new InvalidArgumentException('Expense conversion snapshot does not match the draft.');
            }
        }
        if ($selectedRateType !== null && $this->selectedSnapshot() === null) {
            throw new InvalidArgumentException('Selected expense conversion rate is missing.');
        }
    }

    public function matches(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $purchaseDate,
    ): bool {
        return $this->sourceCurrency->equals($sourceCurrency)
            && $this->targetCurrency->equals($targetCurrency)
            && $this->purchaseDate->format('Y-m-d') === $purchaseDate->format('Y-m-d');
    }

    public function selectedSnapshot(): ?ExpenseConversionSnapshot
    {
        return match ($this->selectedRateType) {
            ExpenseConversionRateType::AUTOMATIC => $this->automaticSnapshot,
            ExpenseConversionRateType::MANUAL => $this->manualSnapshot,
            null => null,
        };
    }

    public function beginLookup(string $idempotencyKey, int $draftRevision, ?string $provider): void
    {
        $this->lookupIdempotencyKey = $idempotencyKey;
        $this->draftRevision = $draftRevision;
        $this->requestedProvider = $provider;
        $this->automaticSnapshot = null;
        $this->selectedRateType = $this->manualSnapshot === null
            ? null
            : ExpenseConversionRateType::MANUAL;
        $this->lookupStatus = ExpenseConversionLookupStatus::LOOKING_UP;
    }

    public function useAutomatic(ExpenseConversionSnapshot $snapshot, int $draftRevision): void
    {
        $this->automaticSnapshot = $snapshot;
        $this->selectedRateType = ExpenseConversionRateType::AUTOMATIC;
        $this->lookupStatus = ExpenseConversionLookupStatus::AVAILABLE;
        $this->lookupIdempotencyKey = null;
        $this->draftRevision = $draftRevision;
    }

    public function useManual(ExpenseConversionSnapshot $snapshot, int $draftRevision): void
    {
        $this->manualSnapshot = $snapshot;
        $this->selectedRateType = ExpenseConversionRateType::MANUAL;
        $this->lookupStatus = ExpenseConversionLookupStatus::AVAILABLE;
        $this->lookupIdempotencyKey = null;
        $this->draftRevision = $draftRevision;
    }

    public function selectAutomatic(int $draftRevision): bool
    {
        if ($this->automaticSnapshot === null) {
            return false;
        }

        $this->selectedRateType = ExpenseConversionRateType::AUTOMATIC;
        $this->lookupStatus = ExpenseConversionLookupStatus::AVAILABLE;
        $this->draftRevision = $draftRevision;

        return true;
    }

    public function markUnavailable(int $draftRevision): void
    {
        $this->lookupStatus = ExpenseConversionLookupStatus::UNAVAILABLE;
        $this->lookupIdempotencyKey = null;
        $this->draftRevision = $draftRevision;
    }

    public function markTechnicalFailure(int $draftRevision): void
    {
        $this->lookupStatus = ExpenseConversionLookupStatus::TECHNICAL_FAILURE;
        $this->lookupIdempotencyKey = null;
        $this->draftRevision = $draftRevision;
    }

    public function retryAfterTechnicalFailure(int $draftRevision): bool
    {
        if ($this->lookupStatus !== ExpenseConversionLookupStatus::TECHNICAL_FAILURE) {
            return false;
        }

        ++$this->lookupAttempt;
        $this->lookupIdempotencyKey = null;
        $this->draftRevision = $draftRevision;
        $this->lookupStatus = ExpenseConversionLookupStatus::NOT_REQUESTED;

        return true;
    }

    public function markSettingsChanged(int $draftRevision): void
    {
        $this->lookupStatus = ExpenseConversionLookupStatus::SETTINGS_CHANGED;
        $this->lookupIdempotencyKey = null;
        $this->draftRevision = $draftRevision;
    }

    public function advanceRevision(int $draftRevision): void
    {
        $this->draftRevision = $draftRevision;
    }

    public function refreshSettings(?string $provider, Timezone $timezone, int $draftRevision): void
    {
        if ($this->requestedProvider === $provider && $this->requestedTimezone?->equals($timezone) === true) {
            if ($this->lookupStatus === ExpenseConversionLookupStatus::SETTINGS_CHANGED) {
                ++$this->lookupAttempt;
                $this->lookupIdempotencyKey = null;
                $this->draftRevision = $draftRevision;
                $this->lookupStatus = ExpenseConversionLookupStatus::NOT_REQUESTED;
                return;
            }

            $this->advanceRevision($draftRevision);
            return;
        }

        ++$this->lookupAttempt;
        $this->requestedProvider = $provider;
        $this->requestedTimezone = $timezone;
        $this->automaticSnapshot = null;
        $this->lookupIdempotencyKey = null;
        $this->draftRevision = $draftRevision;
        $this->lookupStatus = $this->manualSnapshot === null
            ? ExpenseConversionLookupStatus::NOT_REQUESTED
            : ExpenseConversionLookupStatus::AVAILABLE;
        $this->selectedRateType = $this->manualSnapshot === null
            ? null
            : ExpenseConversionRateType::MANUAL;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'source_currency' => (string) $this->sourceCurrency,
            'target_currency' => (string) $this->targetCurrency,
            'purchase_date' => $this->purchaseDate->format('Y-m-d'),
            'requested_provider' => $this->requestedProvider,
            'requested_timezone' => $this->requestedTimezone === null ? null : (string) $this->requestedTimezone,
            'draft_revision' => $this->draftRevision,
            'lookup_attempt' => $this->lookupAttempt,
            'lookup_status' => $this->lookupStatus->value,
            'lookup_idempotency_key' => $this->lookupIdempotencyKey,
            'automatic_snapshot' => $this->automaticSnapshot?->toArray(),
            'manual_snapshot' => $this->manualSnapshot?->toArray(),
            'selected_rate_type' => $this->selectedRateType?->value,
        ];
    }

    /** @param array<string, mixed> $payload */
    public static function fromArray(array $payload): ?self
    {
        $status = is_string($payload['lookup_status'] ?? null)
            ? ExpenseConversionLookupStatus::tryFrom($payload['lookup_status'])
            : null;
        $selectedRateType = is_string($payload['selected_rate_type'] ?? null)
            ? ExpenseConversionRateType::tryFrom($payload['selected_rate_type'])
            : null;
        $automatic = $payload['automatic_snapshot'] ?? null;
        $manual = $payload['manual_snapshot'] ?? null;
        $idempotencyKey = $payload['lookup_idempotency_key'] ?? null;
        $requestedTimezone = $payload['requested_timezone'] ?? null;
        $requestedProvider = $payload['requested_provider'] ?? null;
        $revision = $payload['draft_revision'] ?? null;
        $lookupAttempt = $payload['lookup_attempt'] ?? 0;
        if (
            $status === null
            || (isset($payload['selected_rate_type']) && $selectedRateType === null)
            || !is_int($revision)
            || !is_int($lookupAttempt)
            || $lookupAttempt < 0
            || ($requestedProvider !== null && !is_string($requestedProvider))
            || ($idempotencyKey !== null && !is_string($idempotencyKey))
            || ($requestedTimezone !== null && !is_string($requestedTimezone))
            || ($automatic !== null && !is_array($automatic))
            || ($manual !== null && !is_array($manual))
        ) {
            return null;
        }

        $purchaseDateValue = $payload['purchase_date'] ?? null;
        if (!is_string($purchaseDateValue) || preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $purchaseDateValue) !== 1) {
            return null;
        }
        $purchaseDate = DateTimeImmutable::createFromFormat('!Y-m-d', $purchaseDateValue, new DateTimeZone('UTC'));
        if ($purchaseDate === false || $purchaseDate->format('Y-m-d') !== $purchaseDateValue) {
            return null;
        }

        try {
            return new self(
                sourceCurrency: CurrencyCode::fromString(self::requiredString($payload, 'source_currency')),
                targetCurrency: CurrencyCode::fromString(self::requiredString($payload, 'target_currency')),
                purchaseDate: $purchaseDate,
                requestedProvider: $requestedProvider,
                draftRevision: $revision,
                lookupStatus: $status,
                lookupIdempotencyKey: $idempotencyKey,
                automaticSnapshot: $automatic === null ? null : ExpenseConversionSnapshot::fromArray($automatic),
                manualSnapshot: $manual === null ? null : ExpenseConversionSnapshot::fromArray($manual),
                selectedRateType: $selectedRateType,
                requestedTimezone: $requestedTimezone === null ? null : Timezone::fromString($requestedTimezone),
                lookupAttempt: $lookupAttempt,
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $payload */
    public static function fromAcceptedSnapshot(array $payload): self
    {
        $snapshot = $payload['snapshot'] ?? null;
        if (!is_array($snapshot)) {
            throw new \InvalidArgumentException('Invalid accepted expense conversion snapshot.');
        }
        $requestedProvider = $payload['requested_provider'] ?? ($snapshot['requested_provider'] ?? null);
        if ($requestedProvider !== null && !is_string($requestedProvider)) {
            throw new \InvalidArgumentException('Invalid accepted expense conversion snapshot.');
        }

        $quote = ExpenseConversionSnapshot::fromArray($snapshot);
        $draft = new self(
            sourceCurrency: $quote->sourceCurrency,
            targetCurrency: $quote->targetCurrency,
            purchaseDate: $quote->requestedRateDate,
            requestedProvider: $requestedProvider,
            draftRevision: 0,
            lookupStatus: ExpenseConversionLookupStatus::AVAILABLE,
            automaticSnapshot: $quote->rateType === ExpenseConversionRateType::AUTOMATIC ? $quote : null,
            manualSnapshot: $quote->rateType === ExpenseConversionRateType::MANUAL ? $quote : null,
            selectedRateType: $quote->rateType,
        );
        return $draft;
    }

    /** @param array<string, mixed> $payload */
    private static function requiredString(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;
        if (!is_string($value)) {
            throw new InvalidArgumentException('Invalid expense conversion draft.');
        }

        return $value;
    }
}
