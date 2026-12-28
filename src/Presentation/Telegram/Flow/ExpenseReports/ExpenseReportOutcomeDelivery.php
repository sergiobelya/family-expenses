<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\Interaction\UserInteractionStateRepositoryInterface;
use App\Presentation\Telegram\Inbox\TelegramChatFenceCoordinatorInterface;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Reporting\Application\Message\GenerateExpenseReportMessage;
use App\Reporting\Application\Message\ExpenseReportProcessingStatus;
use App\Reporting\Application\Api\ExpenseReportGenerationServiceInterface;
use App\Reporting\Application\Api\ExpenseReportServiceInterface;
use App\Reporting\Application\Result\ExpenseReportView;
use App\Reporting\Domain\ValueObject\ExpenseReportFailureReason;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class ExpenseReportOutcomeDelivery implements ExpenseReportOutcomeDeliveryInterface
{
    public function __construct(
        private CommandExecutionStoreInterface $executions,
        private ExpenseReportServiceInterface $reports,
        private ExpenseReportGenerationServiceInterface $generation,
        private RedisExpenseReportTelegramStateRepository $telegramStates,
        private UserInteractionStateRepositoryInterface $stateRepository,
        private TelegramChatFenceCoordinatorInterface $chatFenceCoordinator,
        private ExpenseReportSessionPresenterInterface $presenter,
        private ExpenseReportResultScreen $resultScreen,
        private ExpenseReportRateRequirementsFinder $requirementsFinder,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    public function deliverByIdempotencyKey(string $idempotencyKey): void
    {
        $execution = $this->executions->findByIdempotencyKey($idempotencyKey);
        if ($execution !== null) {
            $this->deliver($execution);
        }
    }

    #[\Override]
    public function deliverPendingForUser(TelegramFamilyMemberContext $context): bool
    {
        $executions = $this->executions->findUndeliveredForCommandAndUserAndFamily(
            GenerateExpenseReportMessage::TYPE,
            (string) $context->user->getId(),
            (string) $context->activeFamily->familyId,
        );
        foreach ($executions as $execution) {
            if ($this->deliver($execution, $context)) {
                return true;
            }
        }

        return false;
    }

    #[\Override]
    public function deliverCurrent(ExpenseReportSession $session): bool
    {
        $generationRevision = $session->generationRevision
            ?? ($session->status === ExpenseReportStatus::GENERATING ? $session->revision : null);
        if ($generationRevision === null) {
            return false;
        }
        $key = GenerateExpenseReportMessage::idempotencyKeyFor(
            ExpenseReportId::fromString($session->id),
            $generationRevision,
        );
        $execution = $this->executions->findByIdempotencyKey($key);
        if ($execution === null || $execution->status === CommandExecutionStatus::PENDING) {
            return false;
        }

        return $this->deliver($execution);
    }

    private function deliver(
        CommandExecution $execution,
        ?TelegramFamilyMemberContext $recoveryContext = null,
    ): bool {
        if (
            $execution->commandType !== GenerateExpenseReportMessage::TYPE
            || $execution->deliveredAt !== null
            || $execution->status === CommandExecutionStatus::PENDING
        ) {
            return $execution->deliveredAt !== null;
        }

        try {
            $message = GenerateExpenseReportMessage::fromPayload($execution->requestPayload);
            $status = null;
            $unavailable = [];
            if ($execution->status === CommandExecutionStatus::FAILED) {
                $this->generation->markFailedAfterRetries(
                    $message->reportId,
                    $message->familyId,
                    $message->requestedByUserId,
                    $message->generationRevision,
                    ExpenseReportFailureReason::PROCESSING_FAILED,
                );
                $view = $this->reports->find(
                    (string) $message->reportId,
                    $message->familyId,
                    $message->requestedByUserId,
                );
                if (
                    $view === null
                    || !in_array($view->status, [ExpenseReportStatus::DRAFT, ExpenseReportStatus::FAILED], true)
                    || $view->revision < $message->generationRevision + 1
                ) {
                    $this->markDelivered($execution);

                    return false;
                }
            } else {
                $payload = $execution->outcomePayload;
                if ($payload === null) {
                    throw new \UnexpectedValueException('Expense report execution has no outcome payload.');
                }
                $statusValue = $payload['status'] ?? null;
                $status = is_string($statusValue) ? ExpenseReportProcessingStatus::tryFrom($statusValue) : null;
                $unavailable = $payload['unavailable_currencies'] ?? [];
                if ($status === null || !is_array($unavailable)) {
                    throw new \UnexpectedValueException('Expense report execution outcome is malformed.');
                }
                $unavailable = array_values($unavailable);
                if (in_array($status, [
                    ExpenseReportProcessingStatus::SESSION_EXPIRED,
                    ExpenseReportProcessingStatus::SESSION_CHANGED,
                    ExpenseReportProcessingStatus::ACCESS_REVOKED,
                ], true)) {
                    $this->markDelivered($execution);

                    return false;
                }

                $view = $this->reports->find(
                    (string) $message->reportId,
                    $message->familyId,
                    $message->requestedByUserId,
                );
                if ($view === null) {
                    $this->markDelivered($execution);

                    return false;
                }
                if (
                    $status === ExpenseReportProcessingStatus::RATE_UNAVAILABLE
                    && $view->revision > $message->generationRevision + 1
                ) {
                    $status = ExpenseReportProcessingStatus::SETTINGS_CHANGED;
                }
                if (!$this->isCurrent($message, $status, $view->status, $view->revision)) {
                    $this->markDelivered($execution);

                    return false;
                }
            }

            $storedTelegramState = $this->telegramStates->find(
                (string) $message->reportId,
                (string) $message->requestedByUserId,
            );
            $rebound = $storedTelegramState === null || !$storedTelegramState->familyId->equals($message->familyId);
            $telegramState = $rebound
                ? ($recoveryContext === null ? null : $this->presenter->createRecoveryDeliveryState($view, $recoveryContext))
                : $storedTelegramState;
            if ($telegramState === null) {
                return false;
            }

            $chatId = $telegramState->chatId;
            $telegramUserId = $telegramState->telegramUserId;
            $fenceLease = $this->chatFenceCoordinator->tryEnter($chatId, $telegramUserId);
            if ($fenceLease === null) {
                return false;
            }

            try {
                $latestTelegramState = $this->telegramStates->find(
                    (string) $message->reportId,
                    (string) $message->requestedByUserId,
                );
                if ($latestTelegramState !== null) {
                    if (
                        $latestTelegramState->chatId !== $fenceLease->fence->resourceId
                        || $latestTelegramState->telegramUserId !== $telegramState->telegramUserId
                    ) {
                        return false;
                    }
                    $storedTelegramState = $latestTelegramState;
                    $rebound = !$storedTelegramState->familyId->equals($message->familyId);
                    $telegramState = $rebound
                        ? ($recoveryContext === null
                            ? null
                            : $this->presenter->createRecoveryDeliveryState($view, $recoveryContext))
                        : $storedTelegramState;
                    if ($telegramState === null) {
                        return false;
                    }
                } elseif ($storedTelegramState !== null) {
                    if ($recoveryContext === null) {
                        return false;
                    }
                    $telegramState = $this->presenter->createRecoveryDeliveryState($view, $recoveryContext);
                    if ($telegramState === null) {
                        return false;
                    }
                    $rebound = true;
                }

                if (
                    $telegramState->chatId !== $fenceLease->fence->resourceId
                    || $telegramState->telegramUserId !== $telegramUserId
                ) {
                    return false;
                }

                $interactionState = $rebound
                    ? null
                    : $this->stateRepository->get($telegramState->telegramUserId);
                $interaction = ExpenseReportInteractionState::fromUserState($interactionState);
                if ($interaction !== null && $interaction->sessionId() !== (string) $message->reportId) {
                    if ($recoveryContext === null) {
                        return false;
                    }
                    $telegramState = $this->presenter->createRecoveryDeliveryState($view, $recoveryContext);
                    if ($telegramState === null) {
                        return false;
                    }
                    $interactionState = null;
                    $interaction = null;
                }
                if ($interaction !== null && $interaction->step !== ExpenseReportInteractionState::PROCESSING) {
                    $this->markDelivered($execution);

                    return false;
                }
                if ($interaction === null) {
                    $interactionState = null;
                }

                if ($execution->status === CommandExecutionStatus::FAILED) {
                    $session = $this->present($view, $telegramState, $interactionState);
                    if ($view->status === ExpenseReportStatus::DRAFT) {
                        $messageId = $this->resultScreen->showFailure(
                            $session,
                            $telegramState->progressMessageId,
                            'expense.report.settings_changed',
                            false,
                        );
                        $this->saveDeliveryState(
                            $telegramState,
                            $session,
                            ExpenseReportInteractionState::OUTCOME_ERROR,
                            $messageId,
                            ['message_key' => 'expense.report.settings_changed', 'has_rate_choices' => false],
                        );
                        $this->markDelivered($execution);

                        return true;
                    }
                    $hasRateChoices = $this->requirementsFinder->find($session)->requirements !== [];
                    $messageId = $this->resultScreen->showFailure(
                        $session,
                        $telegramState->progressMessageId,
                        'expense.report.technical_failure',
                        true,
                        $hasRateChoices,
                    );
                    $this->saveDeliveryState(
                        $telegramState,
                        $session,
                        ExpenseReportInteractionState::OUTCOME_ERROR,
                        $messageId,
                        ['message_key' => 'expense.report.technical_failure', 'has_rate_choices' => $hasRateChoices],
                    );
                    $this->markDelivered($execution);

                    return true;
                }

                /** @var ExpenseReportProcessingStatus $status */
                $session = $this->present($view, $telegramState, $interactionState);
                $this->deliverOutcome($status, $unavailable, $session, $telegramState);
                $this->markDelivered($execution);

                return true;
            } finally {
                $this->chatFenceCoordinator->release($fenceLease);
            }
        } catch (NotFamilyMemberException) {
            $this->markDelivered($execution);

            return false;
        } catch (Throwable $exception) {
            $this->logger->error('Failed to deliver expense report outcome.', [
                'idempotency_key' => $execution->idempotencyKey,
                'exception' => $exception,
            ]);

            return false;
        }
    }

    /** @param list<mixed> $unavailable */
    private function deliverOutcome(
        ExpenseReportProcessingStatus $status,
        array $unavailable,
        ExpenseReportSession $session,
        ExpenseReportTelegramState $telegramState,
    ): void {
        if ($status === ExpenseReportProcessingStatus::GENERATED && $session->result !== null) {
            $messageId = $this->resultScreen->showReport($session, $session->result, 0, $telegramState->progressMessageId);
            $this->saveDeliveryState($telegramState, $session, ExpenseReportInteractionState::RESULT, $messageId);

            return;
        }
        if ($status === ExpenseReportProcessingStatus::RATE_UNAVAILABLE && $session->status === ExpenseReportStatus::DRAFT) {
            $currencies = array_values(array_filter($unavailable, is_string(...)));
            $requirements = $this->requirementsFinder->find($session);
            $messageId = $this->resultScreen->showUnavailableChoices(
                $session,
                $requirements,
                $currencies,
                $telegramState->progressMessageId,
            );
            $this->saveDeliveryState(
                $telegramState,
                $session,
                ExpenseReportInteractionState::RATE_CHOICES,
                $messageId,
                ['unavailable_currencies' => $currencies],
            );

            return;
        }
        if ($status === ExpenseReportProcessingStatus::SETTINGS_CHANGED && $session->status === ExpenseReportStatus::DRAFT) {
            $messageId = $this->resultScreen->showFailure(
                $session,
                $telegramState->progressMessageId,
                'expense.report.settings_changed',
                false,
            );
            $this->saveDeliveryState(
                $telegramState,
                $session,
                ExpenseReportInteractionState::OUTCOME_ERROR,
                $messageId,
                ['message_key' => 'expense.report.settings_changed', 'has_rate_choices' => false],
            );

            return;
        }

        throw new \UnexpectedValueException('Report status does not match the persisted report state.');
    }

    private function present(
        ExpenseReportView $view,
        ExpenseReportTelegramState $telegramState,
        ?UserInteractionState $interactionState,
    ): ExpenseReportSession {
        return $this->presenter->presentForDelivery(
            $view,
            $telegramState,
            $interactionState,
        );
    }

    /** @param array<string, mixed> $extraData */
    private function saveDeliveryState(
        ExpenseReportTelegramState $telegramState,
        ExpenseReportSession $session,
        string $step,
        int $messageId,
        array $extraData = [],
    ): void {
        $this->presenter->saveDeliveryInteraction($telegramState, $session, $step, $messageId, $extraData);
    }

    private function isCurrent(
        GenerateExpenseReportMessage $message,
        ExpenseReportProcessingStatus $outcomeStatus,
        ExpenseReportStatus $reportStatus,
        int $reportRevision,
    ): bool {
        return match ($outcomeStatus) {
            ExpenseReportProcessingStatus::GENERATED
                => $reportStatus === ExpenseReportStatus::GENERATED
                    && $reportRevision === $message->generationRevision + 1,
            ExpenseReportProcessingStatus::RATE_UNAVAILABLE
                => $reportStatus === ExpenseReportStatus::DRAFT && $reportRevision === $message->generationRevision + 1,
            ExpenseReportProcessingStatus::SETTINGS_CHANGED
                => $reportStatus === ExpenseReportStatus::DRAFT && $reportRevision >= $message->generationRevision + 1,
            default => false,
        };
    }

    private function markDelivered(CommandExecution $execution): void
    {
        $this->executions->markDelivered($execution->idempotencyKey, $this->clock->now());
    }
}
