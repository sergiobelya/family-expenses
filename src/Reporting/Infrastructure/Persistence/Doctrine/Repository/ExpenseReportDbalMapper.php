<?php

namespace App\Reporting\Infrastructure\Persistence\Doctrine\Repository;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Domain\Entity\ExpenseReport;
use App\Reporting\Domain\Exception\ExpenseReportError;
use App\Reporting\Domain\Exception\InvalidExpenseReportException;
use App\Reporting\Domain\ValueObject\ExpenseReportFailureReason;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use App\Reporting\Domain\ValueObject\ExpenseReportPeriod;
use App\Reporting\Domain\ValueObject\ExpenseReportSettings;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use DateTimeZone;

final readonly class ExpenseReportDbalMapper
{
    public function __construct(private ExpenseReportDbalChildRepository $children) {}

    /**
     * @param array<string, mixed> $row
     */
    public function map(array $row): ExpenseReport
    {
        $settings = new ExpenseReportSettings(
            new ExpenseReportPeriod((string) $row['period_start'], (string) $row['period_end']),
            CurrencyCode::fromString((string) $row['reporting_currency']),
            Timezone::fromString((string) $row['timezone']),
            $row['rate_provider_id'] === null ? null : (string) $row['rate_provider_id'],
            ReportTimeGrouping::from((string) $row['time_grouping']),
            self::boolValue($row['group_by_store']),
            self::boolValue($row['group_by_category']),
        );
        $reportId = ExpenseReportId::fromString((string) $row['id']);
        $familyId = (string) $row['family_id'];
        $result = $this->children->findResult($row, $settings->calculationSettings());

        return ExpenseReport::reconstitute(
            $reportId,
            FamilyId::fromString($familyId),
            UserId::fromString((string) $row['created_by_user_id']),
            $settings,
            ExpenseReportStatus::from((string) $row['status']),
            (int) $row['revision'],
            self::parseDateTime((string) $row['created_at']),
            self::parseDateTime((string) $row['updated_at']),
            $this->children->findRateChoices($familyId, $reportId),
            $row['generation_started_at'] === null
                ? null
                : self::parseDateTime((string) $row['generation_started_at']),
            $row['completed_at'] === null ? null : self::parseDateTime((string) $row['completed_at']),
            $result,
            $row['failure_reason'] === null
                ? null
                : ExpenseReportFailureReason::from((string) $row['failure_reason']),
        );
    }

    private static function parseDateTime(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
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
