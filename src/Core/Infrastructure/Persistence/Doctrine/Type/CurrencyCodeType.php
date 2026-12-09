<?php

namespace App\Core\Infrastructure\Persistence\Doctrine\Type;

use App\Core\Domain\ValueObject\CurrencyCode;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;
use InvalidArgumentException;

final class CurrencyCodeType extends Type
{
    public function getName(): string
    {
        return 'currency_code';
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
        if (!$value instanceof CurrencyCode) {
            throw new InvalidArgumentException('Expected a currency code value object.');
        }

        return (string) $value;
    }

    #[\Override]
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?CurrencyCode
    {
        if ($value === null || $value instanceof CurrencyCode) {
            return $value;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException('Cannot convert database value to a currency code.');
        }

        return CurrencyCode::fromString($value);
    }
}
