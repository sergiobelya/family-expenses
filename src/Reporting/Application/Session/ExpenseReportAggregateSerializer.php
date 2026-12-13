<?php

namespace App\Reporting\Application\Session;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\StoreId;
use App\Reporting\Application\Result\ExpenseReportAggregate;
use App\Reporting\Application\Result\ExpenseReportRateDetail;
use App\Reporting\Application\Result\ExpenseReportRow;
use App\Reporting\Domain\ValueObject\ReportRateBasis;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class ExpenseReportAggregateSerializer
{
    /** @return array<string, mixed> */
    public function serialize(ExpenseReportAggregate $aggregate): array
    {
        return [
            'period_start' => $aggregate->periodStart,
            'period_end' => $aggregate->periodEnd,
            'reporting_currency' => (string) $aggregate->reportingCurrency,
            'time_grouping' => $aggregate->timeGrouping->value,
            'group_by_store' => $aggregate->groupByStore,
            'group_by_category' => $aggregate->groupByCategory,
            'converted_subtotal_minor_units' => $aggregate->convertedSubtotal->getMinorUnits(),
            'expense_count' => $aggregate->expenseCount,
            'unconverted_expense_count' => $aggregate->unconvertedExpenseCount,
            'rows' => array_map($this->serializeRow(...), $aggregate->rows),
            'rate_details' => array_map($this->serializeRateDetail(...), $aggregate->rateDetails),
        ];
    }

    /** @param array<string, mixed> $payload */
    public function deserialize(array $payload): ExpenseReportAggregate
    {
        $grouping = ReportTimeGrouping::tryFrom(self::requiredString($payload, 'time_grouping'));
        $rows = $payload['rows'] ?? null;
        $rateDetails = $payload['rate_details'] ?? null;
        if (
            $grouping === null
            || !is_bool($payload['group_by_store'] ?? null)
            || !is_bool($payload['group_by_category'] ?? null)
            || !is_int($payload['expense_count'] ?? null)
            || !is_int($payload['unconverted_expense_count'] ?? null)
            || $payload['expense_count'] < 0
            || $payload['unconverted_expense_count'] < 0
            || $payload['unconverted_expense_count'] > $payload['expense_count']
            || !is_array($rows)
            || !array_is_list($rows)
            || !is_array($rateDetails)
            || !array_is_list($rateDetails)
        ) {
            throw new InvalidArgumentException('Invalid expense report aggregate payload.');
        }

        $currency = CurrencyCode::fromString(self::requiredString($payload, 'reporting_currency'));

        return new ExpenseReportAggregate(
            self::requiredDateString($payload, 'period_start'),
            self::requiredDateString($payload, 'period_end'),
            $currency,
            $grouping,
            $payload['group_by_store'],
            $payload['group_by_category'],
            MoneyAmount::fromMinorUnitsAllowZero(
                self::requiredString($payload, 'converted_subtotal_minor_units'),
                $currency,
            ),
            $payload['expense_count'],
            $payload['unconverted_expense_count'],
            array_map(fn(mixed $row): ExpenseReportRow => $this->deserializeRow($row, $currency), $rows),
            array_map(fn(mixed $detail): ExpenseReportRateDetail => $this->deserializeRateDetail($detail), $rateDetails),
        );
    }

    /** @return array<string, mixed> */
    private function serializeRow(ExpenseReportRow $row): array
    {
        return [
            'bucket_start' => $row->bucketStart,
            'bucket_end' => $row->bucketEnd,
            'store_id' => $row->storeId === null ? null : (string) $row->storeId,
            'store_name' => $row->storeName,
            'category_id' => $row->categoryId === null ? null : (string) $row->categoryId,
            'category_name' => $row->categoryName,
            'amount_minor_units' => $row->amount->getMinorUnits(),
            'unconverted_expense_count' => $row->unconvertedExpenseCount,
        ];
    }

    /** @return array<string, mixed> */
    private function serializeRateDetail(ExpenseReportRateDetail $detail): array
    {
        return [
            'source_currency' => (string) $detail->sourceCurrency,
            'target_currency' => (string) $detail->targetCurrency,
            'rate_used' => $detail->rateUsed,
            'rate_date' => $detail->rateDate?->format('Y-m-d'),
            'provider' => $detail->provider,
            'requested_provider' => $detail->requestedProvider,
            'provider_fallback_used' => $detail->providerFallbackUsed,
            'basis' => $detail->basis->value,
            'rate_type' => $detail->rateType,
        ];
    }

    private function deserializeRow(mixed $row, CurrencyCode $currency): ExpenseReportRow
    {
        if (!is_array($row) || !is_int($row['unconverted_expense_count'] ?? null) || $row['unconverted_expense_count'] < 0) {
            throw new InvalidArgumentException('Invalid expense report row payload.');
        }

        return new ExpenseReportRow(
            self::nullableString($row, 'bucket_start'),
            self::nullableString($row, 'bucket_end'),
            self::nullableStoreId($row),
            self::nullableString($row, 'store_name'),
            self::nullableCategoryId($row),
            self::nullableString($row, 'category_name'),
            MoneyAmount::fromMinorUnitsAllowZero(self::requiredString($row, 'amount_minor_units'), $currency),
            $row['unconverted_expense_count'],
        );
    }

    private function deserializeRateDetail(mixed $payload): ExpenseReportRateDetail
    {
        if (!is_array($payload)) {
            throw new InvalidArgumentException('Invalid expense report rate detail payload.');
        }
        $basis = ReportRateBasis::tryFrom(self::requiredString($payload, 'basis'));
        $rateDateValue = self::nullableString($payload, 'rate_date');
        if ($basis === null || !is_bool($payload['provider_fallback_used'] ?? null)) {
            throw new InvalidArgumentException('Invalid expense report rate detail payload.');
        }
        /** @var numeric-string $rateUsed */
        $rateUsed = (string) ExchangeRateValue::fromString(self::requiredString($payload, 'rate_used'));

        return new ExpenseReportRateDetail(
            CurrencyCode::fromString(self::requiredString($payload, 'source_currency')),
            CurrencyCode::fromString(self::requiredString($payload, 'target_currency')),
            $rateUsed,
            $rateDateValue === null ? null : self::date($rateDateValue),
            self::nullableString($payload, 'provider'),
            self::nullableString($payload, 'requested_provider'),
            $payload['provider_fallback_used'],
            $basis,
            self::requiredString($payload, 'rate_type'),
        );
    }

    /** @param array<string, mixed> $row */
    private static function nullableStoreId(array $row): ?StoreId
    {
        $value = self::nullableString($row, 'store_id');

        return $value === null ? null : StoreId::fromString($value);
    }

    /** @param array<string, mixed> $row */
    private static function nullableCategoryId(array $row): ?CategoryId
    {
        $value = self::nullableString($row, 'category_id');

        return $value === null ? null : CategoryId::fromString($value);
    }

    /** @param array<string, mixed> $payload */
    private static function nullableString(array $payload, string $key): ?string
    {
        if (!array_key_exists($key, $payload)) {
            throw new InvalidArgumentException('Invalid expense report payload.');
        }
        $value = $payload[$key];
        if ($value !== null && !is_string($value)) {
            throw new InvalidArgumentException('Invalid expense report payload.');
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private static function requiredString(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;
        if (!is_string($value)) {
            throw new InvalidArgumentException('Invalid expense report payload.');
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private static function requiredDateString(array $payload, string $key): string
    {
        $value = self::requiredString($payload, $key);
        self::date($value);

        return $value;
    }

    private static function date(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Invalid expense report date.');
        }

        return $date;
    }
}
