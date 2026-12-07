<?php

namespace App\Currency\Infrastructure\Persistence\Doctrine\Type;

use App\Core\Infrastructure\Persistence\Doctrine\Type\UuidValueObjectType;
use App\Currency\Domain\ValueObject\ExchangeRateId;

final class ExchangeRateIdType extends UuidValueObjectType
{
    #[\Override]
    protected function getValueObjectClass(): string
    {
        return ExchangeRateId::class;
    }

    public function getName(): string
    {
        return 'exchange_rate_id';
    }
}
