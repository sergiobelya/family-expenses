<?php

namespace App\Currency\Domain\ValueObject;

use App\Currency\Domain\Exception\ExchangeRateValidationError;
use App\Currency\Domain\Exception\InvalidExchangeRateException;
use Stringable;

final readonly class ExchangeRateValue implements Stringable
{
    public string $value;

    public function __construct(string $value)
    {
        if (
            preg_match('/^(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $value) !== 1
            || preg_match('/[1-9]/', $value) !== 1
        ) {
            throw new InvalidExchangeRateException(ExchangeRateValidationError::INVALID_VALUE);
        }

        $this->value = $value;
    }

    public static function fromString(string $value): self
    {
        return new self($value);
    }

    #[\Override]
    public function __toString(): string
    {
        return $this->value;
    }
}
