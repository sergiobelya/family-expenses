<?php

namespace App\Reporting\Application\Service;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Application\Transaction\TransactionRunnerInterface;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Exception\ExpenseReportConflictException;
use App\Reporting\Application\Exception\ExpenseReportNotFoundException;
use App\Reporting\Application\Result\ExpenseReportView;
use App\Reporting\Application\Result\ExpenseReportViewMapper;
use App\Reporting\Application\Settings\ExpenseReportFamilySettings;
use App\Reporting\Application\Settings\ExpenseReportFamilySettingsProviderInterface;
use App\Reporting\Domain\Entity\ExpenseReport;
use App\Reporting\Domain\Repository\ExpenseReportRepositoryInterface;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use App\Reporting\Domain\ValueObject\ExpenseReportPeriod;
use App\Reporting\Domain\ValueObject\ExpenseReportSettings;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use LogicException;
use Psr\Clock\ClockInterface;

final readonly class ExpenseReportCreationService
{
    public function __construct(
        private ExpenseReportRepositoryInterface $reports,
        private ExpenseReportFamilySettingsProviderInterface $familySettings,
        private ExpenseReportViewMapper $viewMapper,
        private ClockInterface $clock,
        private CommandExecutionStoreInterface $executions,
        private TransactionRunnerInterface $transactions,
    ) {}

    public function create(
        FamilyId $familyId,
        UserId $createdByUserId,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd,
        ReportTimeGrouping $timeGrouping,
        bool $groupByStore = false,
        bool $groupByCategory = false,
        ?string $idempotencyKey = null,
    ): ExpenseReportView {
        if ($idempotencyKey === null) {
            return $this->createReport(
                $familyId,
                $createdByUserId,
                $periodStart,
                $periodEnd,
                $timeGrouping,
                $groupByStore,
                $groupByCategory,
            );
        }

        return $this->transactions->run(fn(): ExpenseReportView => $this->createWithExecution(
            $familyId,
            $createdByUserId,
            $periodStart,
            $periodEnd,
            $timeGrouping,
            $groupByStore,
            $groupByCategory,
            $idempotencyKey,
        ));
    }

    public function createFrom(
        ExpenseReportId $sourceReportId,
        FamilyId $familyId,
        UserId $createdByUserId,
        int $expectedRevision,
        ?string $idempotencyKey = null,
    ): ExpenseReportView {
        if ($idempotencyKey === null) {
            return $this->createFromSource($sourceReportId, $familyId, $createdByUserId, $expectedRevision);
        }

        return $this->transactions->run(fn(): ExpenseReportView => $this->createFromWithExecution(
            $sourceReportId,
            $familyId,
            $createdByUserId,
            $expectedRevision,
            $idempotencyKey,
        ));
    }

    private function createWithExecution(
        FamilyId $familyId,
        UserId $createdByUserId,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd,
        ReportTimeGrouping $timeGrouping,
        bool $groupByStore,
        bool $groupByCategory,
        string $idempotencyKey,
    ): ExpenseReportView {
        $start = $this->executions->start(
            $idempotencyKey,
            'reports.create',
            $this->requestPayload(
                $familyId,
                $createdByUserId,
                $periodStart,
                $periodEnd,
                $timeGrouping,
                $groupByStore,
                $groupByCategory,
            ),
        );
        if (!$start->created) {
            return $this->reportFromExecution($start->execution, $familyId, $createdByUserId);
        }

        $report = $this->createReport(
            $familyId,
            $createdByUserId,
            $periodStart,
            $periodEnd,
            $timeGrouping,
            $groupByStore,
            $groupByCategory,
        );
        $this->executions->succeed($idempotencyKey, ['report_id' => (string) $report->id]);

        return $report;
    }

    private function createFromWithExecution(
        ExpenseReportId $sourceReportId,
        FamilyId $familyId,
        UserId $createdByUserId,
        int $expectedRevision,
        string $idempotencyKey,
    ): ExpenseReportView {
        $start = $this->executions->start($idempotencyKey, 'reports.create_from', [
            'family_id' => (string) $familyId,
            'requested_by_user_id' => (string) $createdByUserId,
            'source_report_id' => (string) $sourceReportId,
            'expected_revision' => $expectedRevision,
        ]);
        if (!$start->created) {
            return $this->reportFromExecution($start->execution, $familyId, $createdByUserId);
        }

        $report = $this->createFromSource($sourceReportId, $familyId, $createdByUserId, $expectedRevision);
        $this->executions->succeed($idempotencyKey, ['report_id' => (string) $report->id]);

        return $report;
    }

    private function createFromSource(
        ExpenseReportId $sourceReportId,
        FamilyId $familyId,
        UserId $createdByUserId,
        int $expectedRevision,
    ): ExpenseReportView {
        $source = $this->requireOwned($familyId, $createdByUserId, $sourceReportId);
        if ($source->getStatus() !== ExpenseReportStatus::GENERATED || $source->getRevision() !== $expectedRevision) {
            throw ExpenseReportConflictException::changed();
        }
        $settings = $source->getSettings();

        return $this->createReport(
            $familyId,
            $createdByUserId,
            $this->dateInTimezone($settings->period->startDate, $settings->timezone),
            $this->dateInTimezone($settings->period->endDate, $settings->timezone),
            $settings->timeGrouping,
            $settings->groupByStore,
            $settings->groupByCategory,
        );
    }

    private function createReport(
        FamilyId $familyId,
        UserId $createdByUserId,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd,
        ReportTimeGrouping $timeGrouping,
        bool $groupByStore,
        bool $groupByCategory,
    ): ExpenseReportView {
        $family = $this->authorizedSettings($familyId, $createdByUserId);
        $report = ExpenseReport::create(
            $familyId,
            $createdByUserId,
            $this->settings($family, $periodStart, $periodEnd, $timeGrouping, $groupByStore, $groupByCategory),
            $this->clock->now(),
        );
        $this->reports->create($report);

        return $this->viewMapper->map($report);
    }

    private function reportFromExecution(
        CommandExecution $execution,
        FamilyId $familyId,
        UserId $createdByUserId,
    ): ExpenseReportView {
        $reportId = $execution->outcomePayload['report_id'] ?? null;
        if ($execution->status !== CommandExecutionStatus::SUCCEEDED || !is_string($reportId)) {
            throw new LogicException('A completed report creation has no successful result.');
        }
        $this->authorizedSettings($familyId, $createdByUserId);
        $report = $this->reports->find($familyId, $createdByUserId, ExpenseReportId::fromString($reportId))
            ?? throw ExpenseReportNotFoundException::notFound();

        return $this->viewMapper->map($report);
    }

    /** @return array<string, bool|string> */
    private function requestPayload(
        FamilyId $familyId,
        UserId $createdByUserId,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd,
        ReportTimeGrouping $timeGrouping,
        bool $groupByStore,
        bool $groupByCategory,
    ): array {
        return [
            'family_id' => (string) $familyId,
            'requested_by_user_id' => (string) $createdByUserId,
            'period_start' => $periodStart->format(DATE_ATOM),
            'period_end' => $periodEnd->format(DATE_ATOM),
            'time_grouping' => $timeGrouping->value,
            'group_by_store' => $groupByStore,
            'group_by_category' => $groupByCategory,
        ];
    }

    private function requireOwned(FamilyId $familyId, UserId $createdByUserId, ExpenseReportId $reportId): ExpenseReport
    {
        $this->authorizedSettings($familyId, $createdByUserId);

        return $this->reports->find($familyId, $createdByUserId, $reportId)
            ?? throw ExpenseReportNotFoundException::notFound();
    }

    private function settings(
        ExpenseReportFamilySettings $family,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd,
        ReportTimeGrouping $timeGrouping,
        bool $groupByStore,
        bool $groupByCategory,
    ): ExpenseReportSettings {
        return new ExpenseReportSettings(
            ExpenseReportPeriod::fromDateTimes($periodStart, $periodEnd),
            $family->reportingCurrency,
            $family->timezone,
            $family->providerId,
            $timeGrouping,
            $groupByStore,
            $groupByCategory,
        );
    }

    private function dateInTimezone(string $date, Timezone $timezone): DateTimeImmutable
    {
        return new DateTimeImmutable($date, new \DateTimeZone((string) $timezone));
    }

    private function authorizedSettings(FamilyId $familyId, UserId $createdByUserId): ExpenseReportFamilySettings
    {
        return $this->familySettings->findForUser($familyId, $createdByUserId)
            ?? throw NotFamilyMemberException::forFamily((string) $familyId, (string) $createdByUserId);
    }
}
