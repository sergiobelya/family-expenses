<?php

namespace App\Reporting\Application\Service;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\Timezone;
use App\Currency\Application\Api\ExchangeRateResolverInterface;
use App\Reporting\Application\Projection\ExpenseReportAppliedConversion;
use App\Reporting\Application\Projection\ExpenseReportReadExpense;
use App\Reporting\Application\Projection\ExpenseReportResolvedRate;
use App\Reporting\Application\Message\ExpenseReportProcessingOutcome;
use App\Reporting\Application\Message\ExpenseReportProcessingStatus;
use App\Reporting\Application\Query\AggregateExpenseReportQuery;
use App\Reporting\Application\Query\ExpenseReportReadRepositoryInterface;
use App\Reporting\Domain\Entity\ExpenseReportGenerationSnapshot;
use App\Reporting\Domain\ValueObject\ExpenseReportRateChoiceType;
use App\Reporting\Domain\ValueObject\ReportRateBasis;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;

final readonly class ExpenseReportGenerationProcessor implements ExpenseReportGenerationProcessorInterface
{
    public function __construct(
        private ExpenseReportReadRepositoryInterface $readRepository,
        private ExpenseReportAggregator $aggregator,
        private ExchangeRateResolverInterface $rateResolver,
        private ClockInterface $clock,
        private ExpenseReportGenerationProgressPublisherInterface $progressPublisher,
    ) {}

    #[\Override]
    public function generate(ExpenseReportGenerationSnapshot $snapshot): ExpenseReportProcessingOutcome
    {
        $settings = $snapshot->settings;
        $timezone = $settings->timezone;
        $periodStart = $this->date($settings->period->startDate, $timezone);
        $periodEnd = $this->date($settings->period->endDate, $timezone);
        $query = new AggregateExpenseReportQuery(
            $snapshot->familyId,
            $snapshot->requestedByUserId,
            $settings->reportingCurrency,
            $periodStart,
            $periodEnd,
            $settings->timeGrouping,
            $settings->groupByStore,
            $settings->groupByCategory,
        );
        $expenses = $this->readRepository->findExpenses(
            $snapshot->familyId,
            $settings->reportingCurrency,
            $periodStart,
            $periodEnd,
        );
        $unavailable = [];
        $convertedExpenses = [];
        /** @var array<string, ExpenseReportResolvedRate|null> $historicalRates */
        $historicalRates = [];
        /** @var array<string, ExpenseReportResolvedRate|null> $currentRates */
        $currentRates = [];

        foreach ($expenses as $expense) {
            if ($expense->currency->equals($settings->reportingCurrency) || $expense->appliedConversion !== null) {
                $convertedExpenses[] = $expense;
                continue;
            }
            $choice = $snapshot->choiceFor($expense->currency);
            if ($choice?->type === ExpenseReportRateChoiceType::UNCONVERTED) {
                $convertedExpenses[] = $expense;
                continue;
            }
            if ($choice?->type === ExpenseReportRateChoiceType::MANUAL) {
                $convertedExpenses[] = $this->applyManualRate(
                    $expense,
                    $choice->manualRate ?? throw new \LogicException('Manual report rate is missing.'),
                    $settings->reportingCurrency,
                );
                continue;
            }

            $requestedDate = $this->date($expense->purchaseDate, $timezone);
            $rate = $this->historicalRate(
                $expense->currency,
                $settings->reportingCurrency,
                $requestedDate,
                $settings->rateProviderId,
                $timezone,
                $historicalRates,
            );
            if ($rate === null) {
                $rate = $this->currentRate(
                    $expense->currency,
                    $settings->reportingCurrency,
                    $requestedDate,
                    $settings->rateProviderId,
                    $timezone,
                    $currentRates,
                );
            }
            if ($rate === null) {
                $unavailable[(string) $expense->currency] = $expense->currency;
                $convertedExpenses[] = $expense;
                continue;
            }
            $convertedExpenses[] = $this->applyRate($expense, $rate, $settings->reportingCurrency);
        }

        if ($unavailable !== []) {
            return new ExpenseReportProcessingOutcome(
                ExpenseReportProcessingStatus::RATE_UNAVAILABLE,
                unavailableCurrencies: array_values($unavailable),
            );
        }

        $this->progressPublisher->generationStarted($snapshot);

        return new ExpenseReportProcessingOutcome(
            ExpenseReportProcessingStatus::GENERATED,
            $this->aggregator->calculate($query, $convertedExpenses),
        );
    }

    /**
     * @param array<string, ExpenseReportResolvedRate|null> $rates
     */
    private function historicalRate(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $requestedDate,
        ?string $providerId,
        Timezone $timezone,
        array &$rates,
    ): ?ExpenseReportResolvedRate {
        $key = $this->pairKey($sourceCurrency, $targetCurrency) . ':' . $requestedDate->format('Y-m-d');
        if (array_key_exists($key, $rates)) {
            return $rates[$key];
        }
        $resolution = $this->rateResolver->resolve(
            $sourceCurrency,
            $targetCurrency,
            $requestedDate,
            $providerId,
            $timezone,
        );
        $rates[$key] = $resolution !== null
            ? new ExpenseReportResolvedRate(
                $resolution->rate,
                $providerId,
                $resolution->providerFallbackUsed,
                ReportRateBasis::AUTOMATIC_HISTORICAL,
            )
            : null;

        return $rates[$key];
    }

    /**
     * @param array<string, ExpenseReportResolvedRate|null> $rates
     */
    private function currentRate(
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $purchaseDate,
        ?string $providerId,
        Timezone $timezone,
        array &$rates,
    ): ?ExpenseReportResolvedRate {
        $key = $this->pairKey($sourceCurrency, $targetCurrency);
        if (array_key_exists($key, $rates)) {
            return $rates[$key];
        }
        $today = new DateTimeImmutable($this->clock->now()->setTimezone($timezone->toDateTimeZone())->format('Y-m-d'), $timezone->toDateTimeZone());
        if ($today->format('Y-m-d') === $purchaseDate->format('Y-m-d')) {
            $rates[$key] = null;

            return null;
        }
        $resolution = $this->rateResolver->resolve(
            $sourceCurrency,
            $targetCurrency,
            $today,
            $providerId,
            $timezone,
        );
        $rates[$key] = $resolution !== null
            ? new ExpenseReportResolvedRate(
                $resolution->rate,
                $providerId,
                $resolution->providerFallbackUsed,
                ReportRateBasis::CURRENT_RATE_FALLBACK,
            )
            : null;

        return $rates[$key];
    }

    private function applyManualRate(
        ExpenseReportReadExpense $expense,
        ExchangeRateValue $rate,
        CurrencyCode $targetCurrency,
    ): ExpenseReportReadExpense {
        $amount = MoneyAmount::fromMinorUnitsAllowZero($expense->amountMinorUnits, $expense->currency)
            ->multiplyByRate($rate, $targetCurrency);
        /** @var numeric-string $rateValue */
        $rateValue = (string) $rate;
        $conversion = new ExpenseReportAppliedConversion(
            $expense->currency,
            $targetCurrency,
            $amount->getMinorUnits(),
            $rateValue,
            null,
            null,
            null,
            false,
            ReportRateBasis::MANUAL_OVERRIDE,
            'manual',
        );

        return $this->withConversion($expense, $conversion);
    }

    private function applyRate(
        ExpenseReportReadExpense $expense,
        ExpenseReportResolvedRate $resolvedRate,
        CurrencyCode $targetCurrency,
    ): ExpenseReportReadExpense {
        $rate = $resolvedRate->rate;
        $amount = MoneyAmount::fromMinorUnitsAllowZero($expense->amountMinorUnits, $expense->currency)
            ->multiplyByRate($rate->value, $targetCurrency);
        /** @var numeric-string $rateValue */
        $rateValue = (string) $rate->value;
        $conversion = new ExpenseReportAppliedConversion(
            $expense->currency,
            $targetCurrency,
            $amount->getMinorUnits(),
            $rateValue,
            $rate->rateDate,
            $rate->provider,
            $resolvedRate->requestedProvider,
            $resolvedRate->providerFallbackUsed,
            $resolvedRate->basis,
            'automatic',
        );

        return $this->withConversion($expense, $conversion);
    }

    private function withConversion(
        ExpenseReportReadExpense $expense,
        ExpenseReportAppliedConversion $conversion,
    ): ExpenseReportReadExpense {
        return new ExpenseReportReadExpense(
            $expense->expenseId,
            $expense->purchaseDate,
            $expense->storeId,
            $expense->storeName,
            $expense->amountMinorUnits,
            $expense->currency,
            $expense->allocations,
            $conversion,
        );
    }

    private function pairKey(CurrencyCode $sourceCurrency, CurrencyCode $targetCurrency): string
    {
        return (string) $sourceCurrency . ':' . (string) $targetCurrency;
    }

    private function date(string $value, Timezone $timezone): DateTimeImmutable
    {
        return new DateTimeImmutable($value, $timezone->toDateTimeZone());
    }
}
