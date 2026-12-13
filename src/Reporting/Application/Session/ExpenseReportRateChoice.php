<?php

namespace App\Reporting\Application\Session;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use InvalidArgumentException;

final readonly class ExpenseReportRateChoice
{
    private function __construct(
        public CurrencyCode $sourceCurrency,
        public CurrencyCode $targetCurrency,
        public ExpenseReportRateChoiceType $type,
        public ?ExchangeRateValue $manualRate,
    ) {
        if ($sourceCurrency->equals($targetCurrency)) {
            throw new InvalidArgumentException('Report rate choices require distinct currencies.');
        }
        if (($type === ExpenseReportRateChoiceType::MANUAL) !== ($manualRate !== null)) {
            throw new InvalidArgumentException('Manual report rate choice has invalid rate data.');
        }
    }

    public static function automatic(CurrencyCode $sourceCurrency, CurrencyCode $targetCurrency): self
    {
        return new self($sourceCurrency, $targetCurrency, ExpenseReportRateChoiceType::AUTOMATIC, null);
    }

    public static function manual(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        ExchangeRateValue $rate,
    ): self {
        return new self($sourceCurrency, $targetCurrency, ExpenseReportRateChoiceType::MANUAL, $rate);
    }

    public static function unconverted(CurrencyCode $sourceCurrency, CurrencyCode $targetCurrency): self
    {
        return new self($sourceCurrency, $targetCurrency, ExpenseReportRateChoiceType::UNCONVERTED, null);
    }

    public function key(): string
    {
        return (string) $this->sourceCurrency . ':' . (string) $this->targetCurrency;
    }

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return [
            'source_currency' => (string) $this->sourceCurrency,
            'target_currency' => (string) $this->targetCurrency,
            'type' => $this->type->value,
            'manual_rate' => $this->manualRate === null ? null : (string) $this->manualRate,
        ];
    }

    /** @param array<string, mixed> $payload */
    public static function fromArray(array $payload): self
    {
        $type = is_string($payload['type'] ?? null) ? ExpenseReportRateChoiceType::tryFrom($payload['type']) : null;
        $manualRate = $payload['manual_rate'] ?? null;
        if (
            !array_key_exists('manual_rate', $payload)
            || $type === null
            || ($manualRate !== null && !is_string($manualRate))
        ) {
            throw new InvalidArgumentException('Invalid report rate choice.');
        }

        $sourceCurrency = CurrencyCode::fromString(self::requiredString($payload, 'source_currency'));
        $targetCurrency = CurrencyCode::fromString(self::requiredString($payload, 'target_currency'));

        return match ($type) {
            ExpenseReportRateChoiceType::AUTOMATIC => self::automatic($sourceCurrency, $targetCurrency),
            ExpenseReportRateChoiceType::MANUAL => self::manual(
                $sourceCurrency,
                $targetCurrency,
                ExchangeRateValue::fromString($manualRate ?? throw new InvalidArgumentException('Missing manual rate.')),
            ),
            ExpenseReportRateChoiceType::UNCONVERTED => self::unconverted($sourceCurrency, $targetCurrency),
        };
    }

    /** @param array<string, mixed> $payload */
    private static function requiredString(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;
        if (!is_string($value)) {
            throw new InvalidArgumentException('Invalid report rate choice.');
        }

        return $value;
    }
}
