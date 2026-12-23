<?php

namespace App\Reporting\Domain\ValueObject;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Reporting\Domain\Exception\ExpenseReportError;
use App\Reporting\Domain\Exception\InvalidExpenseReportException;

final readonly class ExpenseReportRateChoice
{
    private function __construct(
        public CurrencyCode $sourceCurrency,
        public CurrencyCode $targetCurrency,
        public ExpenseReportRateChoiceType $type,
        public ?ExchangeRateValue $manualRate,
    ) {
        if (
            $sourceCurrency->equals($targetCurrency)
            || (($type === ExpenseReportRateChoiceType::MANUAL) !== ($manualRate !== null))
        ) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_RATE_CHOICE);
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

    public function equals(self $other): bool
    {
        return $this->key() === $other->key()
            && $this->type === $other->type
            && (string) $this->manualRate === (string) $other->manualRate;
    }
}
