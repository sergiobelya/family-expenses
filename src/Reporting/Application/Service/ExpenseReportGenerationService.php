<?php

namespace App\Reporting\Application\Service;

use App\Reporting\Application\Api\ExpenseReportGenerationServiceInterface;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Application\Message\AsyncCommandQueueInterface;
use App\Core\Application\Transaction\TransactionRunnerInterface;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Message\GenerateExpenseReportMessage;
use App\Reporting\Application\Result\ExpenseReportView;
use App\Reporting\Application\Result\ExpenseReportViewMapper;
use App\Reporting\Application\Exception\ExpenseReportConflictException;
use App\Reporting\Application\Exception\ExpenseReportNotFoundException;
use App\Reporting\Application\Settings\ExpenseReportFamilySettings;
use App\Reporting\Application\Settings\ExpenseReportFamilySettingsProviderInterface;
use App\Reporting\Domain\Repository\ExpenseReportRepositoryInterface;
use App\Reporting\Domain\ValueObject\ExpenseReportFailureReason;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use App\Reporting\Domain\ValueObject\ExpenseReportSettings;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use Psr\Clock\ClockInterface;

final readonly class ExpenseReportGenerationService implements ExpenseReportGenerationServiceInterface
{
    public function __construct(
        private ExpenseReportRepositoryInterface $reports,
        private ExpenseReportFamilySettingsProviderInterface $familySettings,
        private AsyncCommandQueueInterface $commandQueue,
        private CommandExecutionStoreInterface $executions,
        private TransactionRunnerInterface $transactions,
        private ExpenseReportViewMapper $viewMapper,
        private ClockInterface $clock,
    ) {}

    #[\Override]
    public function generate(
        ExpenseReportId $reportId,
        FamilyId $familyId,
        UserId $requestedByUserId,
        int $expectedRevision,
        bool $retry = false,
    ): ExpenseReportView {
        return $this->transactions->run(function () use (
            $reportId,
            $familyId,
            $requestedByUserId,
            $expectedRevision,
            $retry,
        ): ExpenseReportView {
            $family = $this->authorizedSettings($familyId, $requestedByUserId);
            $report = $this->reports->find($familyId, $requestedByUserId, $reportId)
                ?? throw ExpenseReportNotFoundException::notFound();
            if ($report->getRevision() !== $expectedRevision) {
                throw ExpenseReportConflictException::changed();
            }
            if ($report->getStatus() === ExpenseReportStatus::GENERATED) {
                return $this->viewMapper->map($report);
            }
            if ($report->getStatus() === ExpenseReportStatus::FAILED && !$retry) {
                return $this->viewMapper->map($report);
            }
            $this->assertCurrentSettings($family, $report->getSettings());

            $previousRevision = $report->getRevision();
            if ($report->getStatus() === ExpenseReportStatus::DRAFT) {
                $snapshot = $report->startGeneration($this->clock->now());
            } elseif ($report->getStatus() === ExpenseReportStatus::FAILED && $retry) {
                $snapshot = $report->retryGeneration($this->clock->now());
            } elseif ($report->getStatus() === ExpenseReportStatus::GENERATING) {
                $snapshot = null;
            } else {
                return $this->viewMapper->map($report);
            }

            if ($snapshot !== null && !$this->reports->save($report, $previousRevision)) {
                throw ExpenseReportConflictException::changed();
            }

            $message = new GenerateExpenseReportMessage(
                $report->getId(),
                $report->getFamilyId(),
                $report->getCreatedByUserId(),
                $report->getRevision(),
            );
            $execution = $this->executions->findByIdempotencyKey($message->idempotencyKey());
            if ($execution === null) {
                $this->commandQueue->enqueueReporting($message, $message->idempotencyKey());
            }

            return $this->viewMapper->map($report);
        });
    }

    public static function generationKey(ExpenseReportId $reportId, int $generationRevision): string
    {
        return 'reports.generate:' . $reportId . ':' . $generationRevision;
    }

    #[\Override]
    public function markFailedAfterRetries(
        ExpenseReportId $reportId,
        FamilyId $familyId,
        UserId $requestedByUserId,
        int $generationRevision,
        ExpenseReportFailureReason $reason,
    ): ?ExpenseReportView {
        $report = $this->reports->find($familyId, $requestedByUserId, $reportId);
        if (
            $report === null
            || $report->getStatus() !== ExpenseReportStatus::GENERATING
            || $report->getRevision() !== $generationRevision
        ) {
            return null;
        }

        $family = $this->familySettings->findForUser($familyId, $requestedByUserId);
        if ($family === null) {
            $report->markFailed(ExpenseReportFailureReason::ACCESS_REVOKED, $this->clock->now());
        } elseif (!$this->settingsMatch($family, $report->getSettings())) {
            $report->returnToDraft($this->clock->now());
        } else {
            $report->markFailed($reason, $this->clock->now());
        }
        if (!$this->reports->save($report, $generationRevision)) {
            return null;
        }

        return $this->viewMapper->map($report);
    }

    private function authorizedSettings(FamilyId $familyId, UserId $userId): ExpenseReportFamilySettings
    {
        return $this->familySettings->findForUser($familyId, $userId)
            ?? throw NotFamilyMemberException::forFamily((string) $familyId, (string) $userId);
    }

    private function assertCurrentSettings(ExpenseReportFamilySettings $current, ExpenseReportSettings $snapshot): void
    {
        if (!$this->settingsMatch($current, $snapshot)) {
            throw ExpenseReportConflictException::changed();
        }
    }

    private function settingsMatch(ExpenseReportFamilySettings $current, ExpenseReportSettings $snapshot): bool
    {
        return $current->reportingCurrency->equals($snapshot->reportingCurrency)
            && (string) $current->timezone === (string) $snapshot->timezone
            && $current->providerId === $snapshot->rateProviderId;
    }
}
