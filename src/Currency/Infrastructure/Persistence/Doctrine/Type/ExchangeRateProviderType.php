<?php

namespace App\Currency\Infrastructure\Persistence\Doctrine\Type;

use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;
use InvalidArgumentException;

final class ExchangeRateProviderType extends Type
{
    public function getName(): string
    {
        return 'exchange_rate_provider';
    }

    #[\Override]
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getStringTypeDeclarationSQL($column);
    }

    #[\Override]
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!$value instanceof ExchangeRateProvider) {
            throw new InvalidArgumentException('Expected an exchange-rate provider value object.');
        }

        return $value->id;
    }

    #[\Override]
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?ExchangeRateProvider
    {
        if ($value === null || $value instanceof ExchangeRateProvider) {
            return $value;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException('Cannot convert database value to an exchange-rate provider.');
        }

        return ExchangeRateProvider::fromString($value);
    }
}
