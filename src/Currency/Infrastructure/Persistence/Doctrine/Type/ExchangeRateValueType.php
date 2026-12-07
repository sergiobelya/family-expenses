<?php

namespace App\Currency\Infrastructure\Persistence\Doctrine\Type;

use App\Currency\Domain\ValueObject\ExchangeRateValue;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;
use InvalidArgumentException;

final class ExchangeRateValueType extends Type
{
    public function getName(): string
    {
        return 'exchange_rate_value';
    }

    #[\Override]
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return 'NUMERIC';
    }

    #[\Override]
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!$value instanceof ExchangeRateValue) {
            throw new InvalidArgumentException('Expected an exchange rate value object.');
        }

        return (string) $value;
    }

    #[\Override]
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?ExchangeRateValue
    {
        if ($value === null || $value instanceof ExchangeRateValue) {
            return $value;
        }
        if (!is_string($value) && !is_int($value)) {
            throw new InvalidArgumentException('Cannot convert database value to an exchange rate.');
        }

        return ExchangeRateValue::fromString((string) $value);
    }
}
