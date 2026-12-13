<?php

namespace App\Reporting\Infrastructure\Persistence\Doctrine\Repository;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Reporting\Application\Projection\ExpenseReportAllocation;
use App\Reporting\Application\Projection\ExpenseReportAppliedConversion;
use App\Reporting\Application\Projection\ExpenseReportReadExpense;
use App\Reporting\Application\Query\ExpenseReportReadRepositoryInterface;
use App\Reporting\Domain\ValueObject\ReportRateBasis;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use LogicException;

final readonly class DbalExpenseReportReadRepository implements ExpenseReportReadRepositoryInterface
{
    private const string FIND_EXPENSES_SQL = <<<'SQL'
        SELECT e.id AS expense_id,
               e.purchase_date::date AS purchase_date,
               e.store_id,
               s.name AS store_name,
               e.amount AS expense_amount,
               e.currency AS expense_currency,
               a.category_id,
               c.name AS category_name,
               a.amount AS allocation_amount,
               conversion.source_currency AS conversion_source_currency,
               conversion.target_currency AS conversion_target_currency,
               conversion.converted_amount AS conversion_amount,
               conversion.rate_used::text AS conversion_rate,
               conversion.rate_date AS conversion_rate_date,
               conversion.provider AS conversion_provider,
               conversion.requested_provider AS conversion_requested_provider,
               conversion.provider_fallback_used,
               conversion.rate_type AS conversion_rate_type
        FROM expenses e
        INNER JOIN stores s
            ON s.id = e.store_id
           AND s.family_id = e.family_id
        INNER JOIN expense_allocations a
            ON a.expense_id = e.id
           AND a.family_id = e.family_id
        INNER JOIN categories c
            ON c.id = a.category_id
           AND c.family_id = e.family_id
        LEFT JOIN expense_conversions conversion
            ON conversion.family_id = e.family_id
           AND conversion.expense_id = e.id
           AND conversion.source_currency = e.currency
           AND conversion.target_currency = :reporting_currency
           AND conversion.superseded_at IS NULL
        WHERE e.family_id = :family_id
          AND e.deleted_at IS NULL
          AND e.purchase_date >= CAST(:period_start AS DATE)
          AND e.purchase_date < CAST(:period_end AS DATE) + INTERVAL '1 day'
        ORDER BY e.purchase_date ASC, e.id ASC, a.category_id ASC
        SQL;

    public function __construct(private Connection $connection) {}

    /**
     * @return list<ExpenseReportReadExpense>
     */
    #[\Override]
    public function findExpenses(
        FamilyId $familyId,
        CurrencyCode $reportingCurrency,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd,
    ): array {
        $rows = $this->connection->fetchAllAssociative(
            self::FIND_EXPENSES_SQL,
            [
                'family_id' => (string) $familyId,
                'reporting_currency' => (string) $reportingCurrency,
                'period_start' => $periodStart->format('Y-m-d'),
                'period_end' => $periodEnd->format('Y-m-d'),
            ],
        );

        return $this->mapExpenses($rows);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<ExpenseReportReadExpense>
     */
    private function mapExpenses(array $rows): array
    {
        /** @var array<string, ExpenseReportReadExpenseBuilder> $expenses */
        $expenses = [];
        foreach ($rows as $row) {
            $expenseId = (string) $row['expense_id'];
            $expenses[$expenseId] ??= $this->newExpenseBuilder($row);
            $expenses[$expenseId]->addAllocation($this->mapAllocation($row));
        }

        return array_map(
            static fn(ExpenseReportReadExpenseBuilder $expense): ExpenseReportReadExpense => $expense->build(),
            array_values($expenses),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function newExpenseBuilder(array $row): ExpenseReportReadExpenseBuilder
    {
        return new ExpenseReportReadExpenseBuilder(
            ExpenseId::fromString((string) $row['expense_id']),
            $this->dateString($row['purchase_date']),
            StoreId::fromString((string) $row['store_id']),
            (string) $row['store_name'],
            $this->minorUnits($row['expense_amount']),
            CurrencyCode::fromString((string) $row['expense_currency']),
            $this->mapConversion($row),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapAllocation(array $row): ExpenseReportAllocation
    {
        return new ExpenseReportAllocation(
            CategoryId::fromString((string) $row['category_id']),
            (string) $row['category_name'],
            $this->minorUnits($row['allocation_amount']),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapConversion(array $row): ?ExpenseReportAppliedConversion
    {
        if ($row['conversion_source_currency'] === null) {
            return null;
        }

        return new ExpenseReportAppliedConversion(
            CurrencyCode::fromString((string) $row['conversion_source_currency']),
            CurrencyCode::fromString((string) $row['conversion_target_currency']),
            $this->minorUnits($row['conversion_amount']),
            $this->decimalRate($row['conversion_rate']),
            $this->parseDate($row['conversion_rate_date']),
            $row['conversion_provider'] === null ? null : (string) $row['conversion_provider'],
            $row['conversion_requested_provider'] === null
                ? null
                : (string) $row['conversion_requested_provider'],
            $this->boolValue($row['provider_fallback_used']),
            ReportRateBasis::SAVED,
            (string) $row['conversion_rate_type'],
        );
    }

    private function dateString(mixed $value): string
    {
        if ($value instanceof DateTimeImmutable) {
            return $value->format('Y-m-d');
        }
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1) {
            return $value;
        }

        throw new LogicException('Expense report read model contains an invalid date.');
    }

    private function parseDate(mixed $value): DateTimeImmutable
    {
        $date = $this->dateString($value);
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new LogicException('Expense report read model contains an invalid rate date.');
        }

        return $parsed;
    }

    private function boolValue(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === '1' || $value === 1;
    }

    /**
     * @return numeric-string
     */
    private function minorUnits(mixed $value): string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value) || preg_match('/^\d+$/D', $value) !== 1 || !is_numeric($value)) {
            throw new LogicException('Expense report read model contains an invalid minor-unit amount.');
        }

        return $value;
    }

    /**
     * @return numeric-string
     */
    private function decimalRate(mixed $value): string
    {
        if (
            !is_string($value)
            || preg_match('/^\d+(?:\.\d+)?$/D', $value) !== 1
            || !is_numeric($value)
        ) {
            throw new LogicException('Expense report read model contains an invalid rate.');
        }

        return $value;
    }
}
