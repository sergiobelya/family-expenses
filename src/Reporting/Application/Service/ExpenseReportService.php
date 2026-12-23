<?php

namespace App\Reporting\Application\Service;

use App\Reporting\Application\Api\ExpenseReportServiceInterface;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Core\Domain\ValueObject\Timezone;
use App\Reporting\Application\Result\ExpenseReportView;
use App\Reporting\Application\Result\ExpenseReportViewMapper;
use App\Reporting\Application\Exception\ExpenseReportConflictException;
use App\Reporting\Application\Exception\ExpenseReportNotFoundException;
use App\Reporting\Application\Settings\ExpenseReportFamilySettings;
use App\Reporting\Application\Settings\ExpenseReportFamilySettingsProviderInterface;
use App\Reporting\Domain\Entity\ExpenseReport;
use App\Reporting\Domain\Repository\ExpenseReportRepositoryInterface;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use App\Reporting\Domain\ValueObject\ExpenseReportPeriod;
use App\Reporting\Domain\ValueObject\ExpenseReportRateChoice;
use App\Reporting\Domain\ValueObject\ExpenseReportSettings;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;

final readonly class ExpenseReportService implements ExpenseReportServiceInterface
{
    public function __construct(
        private ExpenseReportRepositoryInterface $reports,
        private ExpenseReportFamilySettingsProviderInterface $familySettings,
        private ExpenseReportViewMapper $viewMapper,
        private ClockInterface $clock,
    ) {}

    #[\Override]
    public function create(
        FamilyId $familyId,
        UserId $createdByUserId,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd,
        ReportTimeGrouping $timeGrouping,
        bool $groupByStore = false,
        bool $groupByCategory = false,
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

    #[\Override]
    public function createFrom(
        ExpenseReportId $sourceReportId,
        FamilyId $familyId,
        UserId $createdByUserId,
        int $expectedRevision,
    ): ExpenseReportView {
        $source = $this->requireOwned((string) $sourceReportId, $familyId, $createdByUserId);
        if ($source->getStatus() !== ExpenseReportStatus::GENERATED || $source->getRevision() !== $expectedRevision) {
            throw ExpenseReportConflictException::changed();
        }
        $settings = $source->getSettings();

        return $this->create(
            $familyId,
            $createdByUserId,
            $this->dateInTimezone($settings->period->startDate, $settings->timezone),
            $this->dateInTimezone($settings->period->endDate, $settings->timezone),
            $settings->timeGrouping,
            $settings->groupByStore,
            $settings->groupByCategory,
        );
    }

    #[\Override]
    public function find(
        string $reportId,
        FamilyId $familyId,
        UserId $createdByUserId,
    ): ?ExpenseReportView {
        $family = $this->authorizedSettings($familyId, $createdByUserId);
        $report = $this->reports->find($familyId, $createdByUserId, ExpenseReportId::fromString($reportId));
        if ($report === null) {
            return null;
        }

        if ($report->getStatus() === ExpenseReportStatus::DRAFT) {
            $currentSettings = $this->settings(
                $family,
                $this->dateInTimezone($report->getSettings()->period->startDate, $family->timezone),
                $this->dateInTimezone($report->getSettings()->period->endDate, $family->timezone),
                $report->getSettings()->timeGrouping,
                $report->getSettings()->groupByStore,
                $report->getSettings()->groupByCategory,
            );
            if (!$report->getSettings()->equals($currentSettings)) {
                $revision = $report->getRevision();
                $report->updateSettings($currentSettings, $this->clock->now());
                if (!$this->reports->save($report, $revision)) {
                    throw ExpenseReportConflictException::changed();
                }
            }
        }

        return $this->viewMapper->map($report);
    }

    #[\Override]
    public function updateSettings(
        string $reportId,
        FamilyId $familyId,
        UserId $createdByUserId,
        int $expectedRevision,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd,
        ReportTimeGrouping $timeGrouping,
        bool $groupByStore,
        bool $groupByCategory,
    ): ExpenseReportView {
        $report = $this->requireDraft($reportId, $familyId, $createdByUserId, $expectedRevision);
        $settings = $this->settings(
            $this->authorizedSettings($familyId, $createdByUserId),
            $periodStart,
            $periodEnd,
            $timeGrouping,
            $groupByStore,
            $groupByCategory,
        );
        $revision = $report->getRevision();
        $report->updateSettings($settings, $this->clock->now());
        if ($report->getRevision() !== $revision) {
            $this->saveOrConflict($report, $revision);
        }

        return $this->viewMapper->map($report);
    }

    #[\Override]
    public function setRateChoice(
        string $reportId,
        FamilyId $familyId,
        UserId $createdByUserId,
        int $expectedRevision,
        ExpenseReportRateChoice $choice,
    ): ExpenseReportView {
        $report = $this->requireDraft($reportId, $familyId, $createdByUserId, $expectedRevision);
        $revision = $report->getRevision();
        $report->chooseRate($choice, $this->clock->now());
        if ($report->getRevision() !== $revision) {
            $this->saveOrConflict($report, $revision);
        }

        return $this->viewMapper->map($report);
    }

    /**
     * @param list<ExpenseReportRateChoice> $choices
     */
    #[\Override]
    public function setRateChoices(
        string $reportId,
        FamilyId $familyId,
        UserId $createdByUserId,
        int $expectedRevision,
        array $choices,
    ): ExpenseReportView {
        $report = $this->requireDraft($reportId, $familyId, $createdByUserId, $expectedRevision);
        $revision = $report->getRevision();
        foreach ($choices as $choice) {
            $report->chooseRate($choice, $this->clock->now());
        }
        if ($report->getRevision() !== $revision) {
            $this->saveOrConflict($report, $revision);
        }

        return $this->viewMapper->map($report);
    }

    #[\Override]
    public function requireOwned(
        string $reportId,
        FamilyId $familyId,
        UserId $createdByUserId,
    ): ExpenseReport {
        $this->authorizedSettings($familyId, $createdByUserId);

        return $this->reports->find(
            $familyId,
            $createdByUserId,
            ExpenseReportId::fromString($reportId),
        ) ?? throw ExpenseReportNotFoundException::notFound();
    }

    private function requireDraft(
        string $reportId,
        FamilyId $familyId,
        UserId $createdByUserId,
        int $expectedRevision,
    ): ExpenseReport {
        $report = $this->requireOwned($reportId, $familyId, $createdByUserId);
        if ($report->getRevision() !== $expectedRevision) {
            throw ExpenseReportConflictException::changed();
        }

        return $report;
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

    private function saveOrConflict(ExpenseReport $report, int $revision): void
    {
        if (!$this->reports->save($report, $revision)) {
            throw ExpenseReportConflictException::changed();
        }
    }
}
