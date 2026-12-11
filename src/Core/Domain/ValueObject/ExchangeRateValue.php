<?php

namespace App\Core\Domain\ValueObject;

use App\Core\Domain\Exception\ErrorType;
use App\Core\Domain\Exception\InvalidValueException;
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
            throw new InvalidValueException(ErrorType::EXCHANGE_RATE_VALUE_INVALID);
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
