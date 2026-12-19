<?php

namespace App\Reporting\Application\Session;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Application\Message\AsyncCommandQueueInterface;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Message\GenerateExpenseReportMessage;
use App\Reporting\Application\Settings\ExpenseReportFamilySettings;
use App\Reporting\Application\Settings\ExpenseReportFamilySettingsProviderInterface;

final readonly class ExpenseReportGenerationService
{
    public function __construct(
        private ExpenseReportSessionRepositoryInterface $sessions,
        private ExpenseReportFamilySettingsProviderInterface $familySettings,
        private AsyncCommandQueueInterface $commandQueue,
        private CommandExecutionStoreInterface $executionStore,
        private ExpenseReportAggregateSerializer $aggregateSerializer,
    ) {}

    public function reserveGeneration(
        string $sessionId,
        FamilyId $familyId,
        UserId $requestedByUserId,
        int $privateChatId,
        bool $retry = false,
    ): ExpenseReportGenerationReservation {
        $session = $this->requireSession($sessionId, $familyId, $requestedByUserId, $privateChatId);
        $settings = $this->authorizedSettings($familyId, $requestedByUserId);
        if (!$settings->reportingCurrency->equals($session->reportingCurrency)) {
            throw ExpenseReportSessionConflictException::changed();
        }

        $existing = $this->executionFor($session);
        if ($existing === null && $session->generationKey !== null) {
            return new ExpenseReportGenerationReservation($session, true, true);
        }
        if ($existing !== null) {
            $reservation = $this->reservationForExisting($session, $settings, $retry, $existing);
            if ($reservation !== null) {
                return $reservation;
            }
        }

        $attempt = $session->generationAttempt + ($existing === null ? 0 : 1);
        return $this->saveReservation($session, $attempt);
    }

    private function saveReservation(
        ExpenseReportSession $session,
        int $attempt,
    ): ExpenseReportGenerationReservation {
        $idempotencyKey = 'report:' . hash('sha256', $session->id . ':' . $session->revision . ':' . $attempt);
        $updated = $session->withGeneration($idempotencyKey, $attempt);
        if (!$this->sessions->save($updated, $session->revision, $session->generationKey)) {
            $latest = $this->sessions->find(
                $session->id,
                $session->familyId,
                $session->requestedByUserId,
                $session->privateChatId,
            );
            if ($latest?->generationKey === $idempotencyKey) {
                return new ExpenseReportGenerationReservation($latest, true, true);
            }
            throw ExpenseReportSessionConflictException::changed();
        }

        return new ExpenseReportGenerationReservation($updated, true, true);
    }

    public function enqueueReservedGeneration(ExpenseReportSession $session): CommandExecution
    {
        if ($session->generationKey === null) {
            throw ExpenseReportSessionConflictException::changed();
        }
        $idempotencyKey = $session->generationKey;

        $current = $this->currentReservation($session);

        $existing = $this->executionFor($current);
        if ($existing !== null) {
            return $existing;
        }

        return $this->commandQueue->enqueueReporting(new GenerateExpenseReportMessage(
            $current->id,
            $current->familyId,
            $current->requestedByUserId,
            $current->privateChatId,
            $current->revision,
        ), $idempotencyKey);
    }

    private function reservationForExisting(
        ExpenseReportSession $session,
        ExpenseReportFamilySettings $settings,
        bool $retry,
        CommandExecution $existing,
    ): ?ExpenseReportGenerationReservation {
        if ($existing->status === CommandExecutionStatus::PENDING) {
            return new ExpenseReportGenerationReservation($session, false, true);
        }

        $startNewAttempt = $existing->status === CommandExecutionStatus::FAILED && $retry;
        if ($existing->status === CommandExecutionStatus::SUCCEEDED && $existing->outcomePayload !== null) {
            $outcome = ExpenseReportGenerationOutcome::fromPayload($existing->outcomePayload, $this->aggregateSerializer);
            $recoverableOutcome = in_array($outcome->status, [
                ExpenseReportGenerationStatus::RATE_UNAVAILABLE,
                ExpenseReportGenerationStatus::SETTINGS_CHANGED,
                ExpenseReportGenerationStatus::ACCESS_REVOKED,
            ], true);
            $rateContextChanged = $outcome->providerId !== $settings->providerId
                || $outcome->timezone !== (string) $settings->timezone;
            $startNewAttempt = $recoverableOutcome && ($retry || $rateContextChanged);
        }

        return $startNewAttempt ? null : new ExpenseReportGenerationReservation($session, false, false);
    }

    private function currentReservation(ExpenseReportSession $reservation): ExpenseReportSession
    {
        $settings = $this->authorizedSettings($reservation->familyId, $reservation->requestedByUserId);
        $current = $this->sessions->find(
            $reservation->id,
            $reservation->familyId,
            $reservation->requestedByUserId,
            $reservation->privateChatId,
        ) ?? throw ExpenseReportSessionNotFoundException::expired();
        if (
            $current->revision !== $reservation->revision
            || $current->generationKey !== $reservation->generationKey
            || !$settings->reportingCurrency->equals($current->reportingCurrency)
        ) {
            throw ExpenseReportSessionConflictException::changed();
        }

        return $current;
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
}
