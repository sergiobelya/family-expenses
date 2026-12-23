<?php

namespace App\Reporting\Domain\Calculation;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Reporting\Domain\Exception\ExpenseReportError;
use App\Reporting\Domain\Exception\InvalidExpenseReportException;
use App\Reporting\Domain\ValueObject\ExpenseReportRateType;
use App\Reporting\Domain\ValueObject\ReportRateBasis;
use DateTimeImmutable;

final readonly class ExpenseReportAppliedConversion
{
    public function __construct(
        public CurrencyCode $sourceCurrency,
        public CurrencyCode $targetCurrency,
        public MoneyAmount $convertedAmount,
        public ExchangeRateValue $rateUsed,
        public ?DateTimeImmutable $rateDate,
        public ?string $provider,
        public ?string $requestedProvider,
        public bool $providerFallbackUsed,
        public ReportRateBasis $basis,
        public ExpenseReportRateType $rateType,
    ) {
        if (
            $sourceCurrency->equals($targetCurrency)
            || !$convertedAmount->getCurrency()->equals($targetCurrency)
        ) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_EXPENSE_DATA);
        }
    }
}
