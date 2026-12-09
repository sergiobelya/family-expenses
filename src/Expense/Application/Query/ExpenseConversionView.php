<?php

namespace App\Expense\Application\Query;

use App\Expense\Domain\ValueObject\ExpenseConversionRateType;
use App\Currency\Domain\ValueObject\ExchangeRateId;
use DateTimeImmutable;

final readonly class ExpenseConversionView
{
    public function __construct(
        public string $sourceCurrency,
        public string $targetCurrency,
        public string $rate,
        public DateTimeImmutable $rateDate,
        public ?string $provider,
        public ?string $requestedProvider,
        public bool $providerFallbackUsed,
        public ExpenseConversionRateType $rateType,
        public string $convertedAmount,
        public ?ExchangeRateId $exchangeRateId = null,
    ) {}
}
