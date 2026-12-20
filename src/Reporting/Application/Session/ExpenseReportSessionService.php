<?php

namespace App\Reporting\Application\Session;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Settings\ExpenseReportFamilySettings;
use App\Reporting\Application\Settings\ExpenseReportFamilySettingsProviderInterface;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

final readonly class ExpenseReportSessionService
{
    public function __construct(
        private ExpenseReportSessionRepositoryInterface $sessions,
        private ExpenseReportFamilySettingsProviderInterface $familySettings,
        private CommandExecutionStoreInterface $executionStore,
        private ExpenseReportAggregateSerializer $aggregateSerializer,
        private ClockInterface $clock,
    ) {}

    public function create(
        FamilyId $familyId,
        UserId $requestedByUserId,
        int $privateChatId,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd,
        ReportTimeGrouping $timeGrouping,
        bool $groupByStore = false,
        bool $groupByCategory = false,
        string $familyName = '',
        string $language = 'en',
    ): ExpenseReportSession {
        $settings = $this->authorizedSettings($familyId, $requestedByUserId);
        $now = $this->clock->now();
        $session = new ExpenseReportSession(
            Uuid::v7()->toRfc4122(),
            $familyId,
            $requestedByUserId,
            $privateChatId,
            $settings->reportingCurrency,
            $periodStart,
            $periodEnd,
            $timeGrouping,
            $groupByStore,
            $groupByCategory,
            0,
            [],
            null,
            0,
            null,
            $now->modify('+24 hours'),
            false,
            $familyName,
            $language,
        );
        $this->sessions->create($session);

        return $session;
    }

    public function find(
        string $sessionId,
        FamilyId $familyId,
        UserId $requestedByUserId,
        int $privateChatId,
    ): ?ExpenseReportSession {
        $this->authorizedSettings($familyId, $requestedByUserId);
        $session = $this->sessions->find($sessionId, $familyId, $requestedByUserId, $privateChatId);
        if ($session === null) {
            return null;
        }

        return $this->hydrateResult($session);
    }

    public function updateSettings(
        string $sessionId,
        FamilyId $familyId,
        UserId $requestedByUserId,
        int $privateChatId,
        int $expectedRevision,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd,
        ReportTimeGrouping $timeGrouping,
        bool $groupByStore,
        bool $groupByCategory,
        ?bool $timeGroupingExplicit = null,
    ): ExpenseReportSession {
        $session = $this->requireSession($sessionId, $familyId, $requestedByUserId, $privateChatId);
        if ($session->revision !== $expectedRevision) {
            throw ExpenseReportSessionConflictException::changed();
        }
        $updated = $session->withSettings(
            $periodStart,
            $periodEnd,
            $timeGrouping,
            $groupByStore,
            $groupByCategory,
            $timeGroupingExplicit ?? $session->timeGroupingExplicit,
            $this->clock->now(),
        );
        $this->saveOrConflict($updated, $session);

        return $updated;
    }

    public function setRateChoice(
        string $sessionId,
        FamilyId $familyId,
        UserId $requestedByUserId,
        int $privateChatId,
        int $expectedRevision,
        ExpenseReportRateChoice $choice,
    ): ExpenseReportSession {
        $session = $this->requireSession($sessionId, $familyId, $requestedByUserId, $privateChatId);
        if ($session->revision !== $expectedRevision) {
            throw ExpenseReportSessionConflictException::changed();
        }
        $updated = $session->withRateChoice($choice, $this->clock->now());
        $this->saveOrConflict($updated, $session);

        return $updated;
    }

    /**
     * @param list<ExpenseReportRateChoice> $choices
     */
    public function setRateChoices(
        string $sessionId,
        FamilyId $familyId,
        UserId $requestedByUserId,
        int $privateChatId,
        int $expectedRevision,
        array $choices,
    ): ExpenseReportSession {
        $session = $this->requireSession($sessionId, $familyId, $requestedByUserId, $privateChatId);
        if ($session->revision !== $expectedRevision) {
            throw ExpenseReportSessionConflictException::changed();
        }
        if ($choices === []) {
            return $session;
        }
        $updated = $session->withRateChoices($choices, $this->clock->now());
        $this->saveOrConflict($updated, $session);

        return $updated;
    }


    public function markGenerationStarted(ExpenseReportSession $session): ?ExpenseReportSession
    {
        if ($session->generationKey === null) {
            return null;
        }
        $current = $this->requireSession(
            $session->id,
            $session->familyId,
            $session->requestedByUserId,
            $session->privateChatId,
        );
        if (
            $current->revision !== $session->revision
            || $current->generationKey !== $session->generationKey
        ) {
            return null;
        }
        $updated = $current->withGenerationStage(ExpenseReportGenerationStage::GENERATING);
        if (!$this->sessions->save($updated, $current->revision, $current->generationKey)) {
            return null;
        }

        return $updated;
    }

    public function updateProgressMessageId(ExpenseReportSession $session, int $messageId): ?ExpenseReportSession
    {
        if ($session->generationKey === null || $messageId <= 0) {
            return null;
        }
        $current = $this->requireSession(
            $session->id,
            $session->familyId,
            $session->requestedByUserId,
            $session->privateChatId,
        );
        if (
            $current->revision !== $session->revision
            || $current->generationKey !== $session->generationKey
        ) {
            return null;
        }
        $updated = $current->withProgressMessageId($messageId);
        if (!$this->sessions->save($updated, $current->revision, $current->generationKey)) {
            return null;
        }

        return $updated;
    }

    /** @param list<string> $currencies */
    public function saveUnavailableCurrencies(ExpenseReportSession $session, array $currencies): ?ExpenseReportSession
    {
        if ($session->generationKey === null) {
            return null;
        }
        $current = $this->requireSession(
            $session->id,
            $session->familyId,
            $session->requestedByUserId,
            $session->privateChatId,
        );
        if (
            $current->revision !== $session->revision
            || $current->generationKey !== $session->generationKey
        ) {
            return null;
        }
        $updated = $current->withUnavailableCurrencies($currencies);
        if (!$this->sessions->save($updated, $current->revision, $current->generationKey)) {
            return null;
        }

        return $updated;
    }


    public function findCurrentExecution(
        string $sessionId,
        FamilyId $familyId,
        UserId $requestedByUserId,
        int $privateChatId,
    ): ?CommandExecution {
        return $this->executionFor($this->requireSession($sessionId, $familyId, $requestedByUserId, $privateChatId));
    }

    private function hydrateResult(ExpenseReportSession $session): ExpenseReportSession
    {
        $execution = $this->executionFor($session);
        if (
            $session->result !== null
            || $execution?->status !== CommandExecutionStatus::SUCCEEDED
            || $execution->outcomePayload === null
        ) {
            return $session;
        }
        $outcome = ExpenseReportGenerationOutcome::fromPayload($execution->outcomePayload, $this->aggregateSerializer);
        if ($outcome->status !== ExpenseReportGenerationStatus::GENERATED || $outcome->aggregate === null) {
            return $session;
        }
        $updated = $session->withResult($outcome->aggregate);
        if (!$this->sessions->save($updated, $session->revision, $session->generationKey)) {
            return $this->sessions->find(
                $session->id,
                $session->familyId,
                $session->requestedByUserId,
                $session->privateChatId,
            ) ?? $session;
        }

        return $updated;
    }

    private function requireSession(
        string $sessionId,
        FamilyId $familyId,
        UserId $requestedByUserId,
        int $privateChatId,
    ): ExpenseReportSession {
        $this->authorizedSettings($familyId, $requestedByUserId);

        return $this->sessions->find($sessionId, $familyId, $requestedByUserId, $privateChatId)
            ?? throw ExpenseReportSessionNotFoundException::expired();
    }

    private function authorizedSettings(FamilyId $familyId, UserId $userId): ExpenseReportFamilySettings
    {
        return $this->familySettings->findForUser($familyId, $userId)
            ?? throw NotFamilyMemberException::forFamily((string) $familyId, (string) $userId);
    }

    private function executionFor(ExpenseReportSession $session): ?CommandExecution
    {
        if ($session->generationKey === null) {
            return null;
        }

        return $this->executionStore->findByIdempotencyKey($session->generationKey);
    }

    private function saveOrConflict(ExpenseReportSession $updated, ExpenseReportSession $current): void
    {
        if (!$this->sessions->save($updated, $current->revision, $current->generationKey)) {
            throw ExpenseReportSessionConflictException::changed();
        }
    }
}
