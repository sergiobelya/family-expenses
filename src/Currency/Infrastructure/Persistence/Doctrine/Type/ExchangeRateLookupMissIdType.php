<?php

namespace App\Currency\Infrastructure\Persistence\Doctrine\Type;

use App\Core\Infrastructure\Persistence\Doctrine\Type\UuidValueObjectType;
use App\Currency\Domain\ValueObject\ExchangeRateLookupMissId;

final class ExchangeRateLookupMissIdType extends UuidValueObjectType
{
    #[\Override]
    protected function getValueObjectClass(): string
    {
        return ExchangeRateLookupMissId::class;
    }

    public function getName(): string
    {
        return 'exchange_rate_lookup_miss_id';
    }
}
