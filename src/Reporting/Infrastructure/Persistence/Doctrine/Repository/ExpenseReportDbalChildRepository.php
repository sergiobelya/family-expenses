<?php

namespace App\Reporting\Infrastructure\Persistence\Doctrine\Repository;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\StoreId;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationRateDetail;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationResult;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationRow;
use App\Reporting\Domain\Entity\ExpenseReport;
use App\Reporting\Domain\Exception\ExpenseReportError;
use App\Reporting\Domain\Exception\InvalidExpenseReportException;
use App\Reporting\Domain\ValueObject\ExpenseReportCalculationSettings;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use App\Reporting\Domain\ValueObject\ExpenseReportRateChoice;
use App\Reporting\Domain\ValueObject\ExpenseReportRateChoiceType;
use App\Reporting\Domain\ValueObject\ExpenseReportRateType;
use App\Reporting\Domain\ValueObject\ReportRateBasis;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class ExpenseReportDbalChildRepository
{
    public function __construct(private Connection $connection) {}

    /**
     * @return list<ExpenseReportRateChoice>
     */
    public function findRateChoices(string $familyId, ExpenseReportId $reportId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT source_currency, target_currency, choice_type, manual_rate '
            . 'FROM expense_report_rate_choices WHERE family_id = :family_id AND report_id = :report_id '
            . 'ORDER BY source_currency, target_currency',
            ['family_id' => $familyId, 'report_id' => (string) $reportId],
        );

        return array_map($this->mapRateChoice(...), $rows);
    }

    /**
     * @param array<string, mixed> $reportRow
     */
    public function findResult(array $reportRow, ExpenseReportCalculationSettings $settings): ?ExpenseReportCalculationResult
    {
        if ($reportRow['converted_subtotal_minor_units'] === null) {
            return null;
        }

        $reportId = (string) $reportRow['id'];
        $familyId = (string) $reportRow['family_id'];
        $rows = $this->connection->fetchAllAssociative(
            'SELECT bucket_start, bucket_end, store_id, store_name, category_id, category_name, '
            . 'amount_minor_units, unconverted_expense_count '
            . 'FROM expense_report_rows WHERE family_id = :family_id AND report_id = :report_id ORDER BY row_number',
            ['family_id' => $familyId, 'report_id' => $reportId],
        );
        $rateDetails = $this->connection->fetchAllAssociative(
            'SELECT source_currency, target_currency, rate_used, rate_date, provider, requested_provider, '
            . 'provider_fallback_used, rate_basis, rate_type '
            . 'FROM expense_report_rate_details WHERE family_id = :family_id AND report_id = :report_id '
            . 'ORDER BY detail_number',
            ['family_id' => $familyId, 'report_id' => $reportId],
        );

        return new ExpenseReportCalculationResult(
            $settings,
            MoneyAmount::fromMinorUnitsAllowZero(
                (string) $reportRow['converted_subtotal_minor_units'],
                $settings->reportingCurrency,
            ),
            (int) $reportRow['expense_count'],
            (int) $reportRow['unconverted_expense_count'],
            array_map(fn(array $row): ExpenseReportCalculationRow => $this->mapRow($row, $settings), $rows),
            array_map($this->mapRateDetail(...), $rateDetails),
        );
    }

    public function replace(ExpenseReport $report): void
    {
        $familyId = (string) $report->getFamilyId();
        $reportId = (string) $report->getId();
        $parameters = ['family_id' => $familyId, 'report_id' => $reportId];

        $this->connection->executeStatement(
            'DELETE FROM expense_report_rate_choices WHERE family_id = :family_id AND report_id = :report_id',
            $parameters,
        );
        $this->connection->executeStatement(
            'DELETE FROM expense_report_rows WHERE family_id = :family_id AND report_id = :report_id',
            $parameters,
        );
        $this->connection->executeStatement(
            'DELETE FROM expense_report_rate_details WHERE family_id = :family_id AND report_id = :report_id',
            $parameters,
        );

        foreach ($report->getRateChoices() as $choice) {
            $this->connection->insert('expense_report_rate_choices', [
                ...$parameters,
                'source_currency' => (string) $choice->sourceCurrency,
                'target_currency' => (string) $choice->targetCurrency,
                'choice_type' => $choice->type->value,
                'manual_rate' => $choice->manualRate === null ? null : (string) $choice->manualRate,
            ]);
        }

        $result = $report->getResult();
        if ($result === null) {
            return;
        }

        foreach ($result->rows as $rowNumber => $row) {
            $this->connection->insert('expense_report_rows', [
                ...$parameters,
                'row_number' => $rowNumber,
                'bucket_start' => $row->bucketStart,
                'bucket_end' => $row->bucketEnd,
                'store_id' => $row->storeId === null ? null : (string) $row->storeId,
                'store_name' => $row->storeName,
                'category_id' => $row->categoryId === null ? null : (string) $row->categoryId,
                'category_name' => $row->categoryName,
                'amount_minor_units' => $row->amount->getMinorUnits(),
                'unconverted_expense_count' => $row->unconvertedExpenseCount,
            ]);
        }

        foreach ($result->rateDetails as $detailNumber => $detail) {
            $this->insertRateDetail($parameters, $detailNumber, $detail);
        }
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function insertRateDetail(
        array $parameters,
        int $detailNumber,
        ExpenseReportCalculationRateDetail $detail,
    ): void {
        $this->connection->executeStatement(
            'INSERT INTO expense_report_rate_details '
            . '(family_id, report_id, detail_number, source_currency, target_currency, rate_used, rate_date, '
            . 'provider, requested_provider, provider_fallback_used, rate_basis, rate_type) '
            . 'VALUES (:family_id, :report_id, :detail_number, :source_currency, :target_currency, :rate_used, '
            . ':rate_date, :provider, :requested_provider, :provider_fallback_used, :rate_basis, :rate_type)',
            [
                ...$parameters,
                'detail_number' => $detailNumber,
                'source_currency' => (string) $detail->sourceCurrency,
                'target_currency' => (string) $detail->targetCurrency,
                'rate_used' => (string) $detail->rateUsed,
                'rate_date' => $detail->rateDate?->format('Y-m-d'),
                'provider' => $detail->provider,
                'requested_provider' => $detail->requestedProvider,
                'provider_fallback_used' => $detail->providerFallbackUsed,
                'rate_basis' => $detail->basis->value,
                'rate_type' => $detail->rateType->value,
            ],
            ['provider_fallback_used' => ParameterType::BOOLEAN],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapRateChoice(array $row): ExpenseReportRateChoice
    {
        $source = CurrencyCode::fromString((string) $row['source_currency']);
        $target = CurrencyCode::fromString((string) $row['target_currency']);
        $type = ExpenseReportRateChoiceType::from((string) $row['choice_type']);

        return match ($type) {
            ExpenseReportRateChoiceType::AUTOMATIC => ExpenseReportRateChoice::automatic($source, $target),
            ExpenseReportRateChoiceType::MANUAL => ExpenseReportRateChoice::manual(
                $source,
                $target,
                ExchangeRateValue::fromString((string) $row['manual_rate']),
            ),
            ExpenseReportRateChoiceType::UNCONVERTED => ExpenseReportRateChoice::unconverted($source, $target),
        };
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapRow(array $row, ExpenseReportCalculationSettings $settings): ExpenseReportCalculationRow
    {
        return new ExpenseReportCalculationRow(
            $row['bucket_start'] === null ? null : (string) $row['bucket_start'],
            $row['bucket_end'] === null ? null : (string) $row['bucket_end'],
            $row['store_id'] === null ? null : StoreId::fromString((string) $row['store_id']),
            $row['store_name'] === null ? null : (string) $row['store_name'],
            $row['category_id'] === null ? null : CategoryId::fromString((string) $row['category_id']),
            $row['category_name'] === null ? null : (string) $row['category_name'],
            MoneyAmount::fromMinorUnitsAllowZero(
                (string) $row['amount_minor_units'],
                $settings->reportingCurrency,
            ),
            (int) $row['unconverted_expense_count'],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapRateDetail(array $row): ExpenseReportCalculationRateDetail
    {
        return new ExpenseReportCalculationRateDetail(
            CurrencyCode::fromString((string) $row['source_currency']),
            CurrencyCode::fromString((string) $row['target_currency']),
            ExchangeRateValue::fromString((string) $row['rate_used']),
            $row['rate_date'] === null ? null : self::parseDate((string) $row['rate_date']),
            $row['provider'] === null ? null : (string) $row['provider'],
            $row['requested_provider'] === null ? null : (string) $row['requested_provider'],
            self::boolValue($row['provider_fallback_used']),
            ReportRateBasis::from((string) $row['rate_basis']),
            ExpenseReportRateType::from((string) $row['rate_type']),
        );
    }

    private static function parseDate(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_RESULT);
        }

        return $date;
    }

    private static function boolValue(mixed $value): bool
    {
        return match ($value) {
            true, 1, '1', 't', 'true' => true,
            false, 0, '0', 'f', 'false' => false,
            default => throw new InvalidExpenseReportException(ExpenseReportError::INVALID_RESULT),
        };
    }
}
