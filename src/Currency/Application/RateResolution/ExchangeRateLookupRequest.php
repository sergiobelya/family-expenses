<?php

namespace App\Currency\Application\RateResolution;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class ExchangeRateLookupRequest
{
    public function __construct(
        public FamilyId $familyId,
        public UserId $requestedByUserId,
        public CurrencyCode $sourceCurrency,
        public CurrencyCode $targetCurrency,
        public DateTimeImmutable $requestedRateDate,
        public string $idempotencyKey,
    ) {
        if (trim($idempotencyKey) === '') {
            throw new InvalidArgumentException('Exchange-rate lookup requires an idempotency key.');
        }
        if ($sourceCurrency->equals($targetCurrency)) {
            throw new InvalidArgumentException('An exchange rate is not needed for identical currencies.');
        }
    }
}
