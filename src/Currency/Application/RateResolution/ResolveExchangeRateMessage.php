<?php

namespace App\Currency\Application\RateResolution;

use App\Core\Application\CommandExecution\CommandExecutionRequestPayloadKey;
use App\Core\Application\Message\InteractiveMessageInterface;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class ResolveExchangeRateMessage implements InteractiveMessageInterface
{
    public const string TYPE = 'rates.resolve';

    public function __construct(
        public FamilyId $familyId,
        public UserId $requestedByUserId,
        public CurrencyCode $sourceCurrency,
        public CurrencyCode $targetCurrency,
        public DateTimeImmutable $requestedRateDate,
        public ?string $requestedProvider,
        public Timezone $familyTimezone,
    ) {
        if ($requestedProvider !== null && trim($requestedProvider) === '') {
            throw new InvalidArgumentException('Exchange-rate provider must be null or a non-empty ID.');
        }
        if ($sourceCurrency->equals($targetCurrency)) {
            throw new InvalidArgumentException('An exchange rate is not needed for identical currencies.');
        }
    }

    #[\Override]
    public function getCommandType(): string
    {
        return self::TYPE;
    }

    /** @return array<string, mixed> */
    #[\Override]
    public function toPayload(): array
    {
        return [
            CommandExecutionRequestPayloadKey::FAMILY_ID => (string) $this->familyId,
            CommandExecutionRequestPayloadKey::REQUESTED_BY_USER_ID => (string) $this->requestedByUserId,
            'source_currency' => (string) $this->sourceCurrency,
            'target_currency' => (string) $this->targetCurrency,
            'requested_rate_date' => $this->requestedRateDate->format('Y-m-d'),
            'requested_provider' => $this->requestedProvider,
            'family_timezone' => (string) $this->familyTimezone,
        ];
    }

    /** @param array<string, mixed> $payload */
    public static function fromPayload(array $payload): self
    {
        return new self(
            familyId: FamilyId::fromString(self::requiredString($payload, CommandExecutionRequestPayloadKey::FAMILY_ID)),
            requestedByUserId: UserId::fromString(
                self::requiredString($payload, CommandExecutionRequestPayloadKey::REQUESTED_BY_USER_ID),
            ),
            sourceCurrency: CurrencyCode::fromString(self::requiredString($payload, 'source_currency')),
            targetCurrency: CurrencyCode::fromString(self::requiredString($payload, 'target_currency')),
            requestedRateDate: self::requestedRateDate($payload),
            requestedProvider: self::nullableString($payload, 'requested_provider'),
            familyTimezone: Timezone::fromString(self::requiredString($payload, 'family_timezone')),
        );
    }

    /** @param array<string, mixed> $payload */
    private static function requiredString(array $payload, string $field): string
    {
        $value = $payload[$field] ?? null;
        if (!is_string($value)) {
            throw new InvalidArgumentException('Invalid exchange-rate command payload.');
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private static function nullableString(array $payload, string $field): ?string
    {
        if (!array_key_exists($field, $payload)) {
            throw new InvalidArgumentException('Invalid exchange-rate command payload.');
        }

        $value = $payload[$field];
        if ($value !== null && !is_string($value)) {
            throw new InvalidArgumentException('Invalid exchange-rate command payload.');
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private static function requestedRateDate(array $payload): DateTimeImmutable
    {
        $value = self::requiredString($payload, 'requested_rate_date');
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $value) !== 1) {
            throw new InvalidArgumentException('Invalid requested exchange-rate date.');
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Invalid requested exchange-rate date.');
        }

        return $date;
    }
}
