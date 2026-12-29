<?php

namespace App\Currency\Application\Command;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use DateTimeImmutable;

final readonly class RequestExchangeRateResolutionCommand
{
    public function __construct(
        public FamilyId $familyId,
        public UserId $requestedByUserId,
        public CurrencyCode $sourceCurrency,
        public CurrencyCode $targetCurrency,
        public DateTimeImmutable $requestedRateDate,
        public string $idempotencyKey,
    ) {}
}
