<?php

namespace App\Reporting\Infrastructure\Persistence\Doctrine\Repository;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Domain\Entity\ExpenseReport;
use App\Reporting\Domain\Exception\ExpenseReportError;
use App\Reporting\Domain\Exception\InvalidExpenseReportException;
use App\Reporting\Domain\Repository\ExpenseReportRepositoryInterface;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class DbalExpenseReportRepository implements ExpenseReportRepositoryInterface
{
    public function __construct(
        private Connection $connection,
        private ExpenseReportDbalChildRepository $children,
        private ExpenseReportDbalMapper $mapper,
    ) {}

    #[\Override]
    public function create(ExpenseReport $report): void
    {
        if ($report->getStatus() !== ExpenseReportStatus::DRAFT || $report->getRevision() !== 1) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_STATE_TRANSITION);
        }

        $this->connection->transactional(function () use ($report): void {
            $parameters = $this->reportParameters($report);
            $this->connection->insert('expense_reports', $parameters, $this->parameterTypes());
            $this->children->replace($report);
        });
    }

    #[\Override]
    public function find(
        FamilyId $familyId,
        UserId $createdByUserId,
        ExpenseReportId $reportId,
    ): ?ExpenseReport {
        $row = $this->connection->fetchAssociative(
            'SELECT id, family_id, created_by_user_id, status, revision, period_start, period_end, '
            . 'reporting_currency, timezone, rate_provider_id, time_grouping, group_by_store, group_by_category, '
            . 'created_at, updated_at, generation_started_at, completed_at, failure_reason, '
            . 'converted_subtotal_minor_units, expense_count, unconverted_expense_count '
            . 'FROM expense_reports WHERE id = :id AND family_id = :family_id AND created_by_user_id = :created_by_user_id',
            [
                'id' => (string) $reportId,
                'family_id' => (string) $familyId,
                'created_by_user_id' => (string) $createdByUserId,
            ],
        );

        return $row === false ? null : $this->mapper->map($row);
    }

    #[\Override]
    public function delete(FamilyId $familyId, UserId $createdByUserId, ExpenseReportId $reportId): bool
    {
        return $this->connection->executeStatement(
            'DELETE FROM expense_reports WHERE id = :id AND family_id = :family_id AND created_by_user_id = :created_by_user_id',
            [
                'id' => (string) $reportId,
                'family_id' => (string) $familyId,
                'created_by_user_id' => (string) $createdByUserId,
            ],
        ) === 1;
    }

    #[\Override]
    public function save(ExpenseReport $report, int $expectedRevision): bool
    {
        if ($expectedRevision < 1 || $report->getRevision() <= $expectedRevision) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_STATE_TRANSITION);
        }

        return $this->connection->transactional(function () use ($report, $expectedRevision): bool {
            $parameters = $this->reportParameters($report);
            unset($parameters['created_at']);
            $affected = $this->connection->executeStatement(
                'UPDATE expense_reports SET status = :status, revision = :revision, period_start = :period_start, '
                . 'period_end = :period_end, reporting_currency = :reporting_currency, timezone = :timezone, '
                . 'rate_provider_id = :rate_provider_id, time_grouping = :time_grouping, '
                . 'group_by_store = :group_by_store, group_by_category = :group_by_category, '
                . 'updated_at = :updated_at, generation_started_at = :generation_started_at, '
                . 'completed_at = :completed_at, failure_reason = :failure_reason, '
                . 'converted_subtotal_minor_units = :converted_subtotal_minor_units, '
                . 'expense_count = :expense_count, unconverted_expense_count = :unconverted_expense_count '
                . 'WHERE id = :id AND family_id = :family_id AND created_by_user_id = :created_by_user_id '
                . 'AND revision = :expected_revision',
                [...$parameters, 'expected_revision' => $expectedRevision],
                $this->parameterTypes(),
            );
            if ($affected !== 1) {
                return false;
            }

            $this->children->replace($report);

            return true;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function reportParameters(ExpenseReport $report): array
    {
        $settings = $report->getSettings();
        $result = $report->getResult();

        return [
            'id' => (string) $report->getId(),
            'family_id' => (string) $report->getFamilyId(),
            'created_by_user_id' => (string) $report->getCreatedByUserId(),
            'status' => $report->getStatus()->value,
            'revision' => $report->getRevision(),
            'period_start' => $settings->period->startDate,
            'period_end' => $settings->period->endDate,
            'reporting_currency' => (string) $settings->reportingCurrency,
            'timezone' => $settings->timezone->value,
            'rate_provider_id' => $settings->rateProviderId,
            'time_grouping' => $settings->timeGrouping->value,
            'group_by_store' => $settings->groupByStore,
            'group_by_category' => $settings->groupByCategory,
            'created_at' => self::formatDateTime($report->getCreatedAt()),
            'updated_at' => self::formatDateTime($report->getUpdatedAt()),
            'generation_started_at' => self::formatNullableDateTime($report->getGenerationStartedAt()),
            'completed_at' => self::formatNullableDateTime($report->getCompletedAt()),
            'failure_reason' => $report->getFailureReason()?->value,
            'converted_subtotal_minor_units' => $result?->convertedSubtotal->getMinorUnits(),
            'expense_count' => $result?->expenseCount,
            'unconverted_expense_count' => $result?->unconvertedExpenseCount,
        ];
    }

    /**
     * @return array<string, ParameterType>
     */
    private function parameterTypes(): array
    {
        return [
            'group_by_store' => ParameterType::BOOLEAN,
            'group_by_category' => ParameterType::BOOLEAN,
        ];
    }

    private static function formatDateTime(DateTimeImmutable $dateTime): string
    {
        return $dateTime->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    private static function formatNullableDateTime(?DateTimeImmutable $dateTime): ?string
    {
        return $dateTime === null ? null : self::formatDateTime($dateTime);
    }
}
