<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\Interaction\UserInteractionStateRepositoryInterface;
use App\Reporting\Application\Api\ExpenseReportServiceInterface;
use App\Reporting\Application\Export\ExpenseReportCsvExporter;
use App\Reporting\Application\Message\ExportExpenseReportCsvMessage;
use App\Reporting\Application\Result\ExpenseReportView;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;
use UnexpectedValueException;

final readonly class ExpenseReportCsvExportOutcomeDelivery
{
    public function __construct(
        private CommandExecutionStoreInterface $executions,
        private ExpenseReportServiceInterface $reports,
        private ExpenseReportCsvExporter $csvExporter,
        private RedisExpenseReportTelegramStateRepository $telegramStates,
        private UserInteractionStateRepositoryInterface $interactionStates,
        private ExpenseReportSessionPresenterInterface $presenter,
        private ExpenseReportResultScreen $resultScreen,
        private TelegramApiClientInterface $telegram,
        private ClockInterface $clock,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {}

    public function deliver(CommandExecution $execution, ?TelegramFamilyMemberContext $recoveryContext = null): bool
    {
        if (!$this->isDeliverable($execution)) {
            return false;
        }

        try {
            $message = ExportExpenseReportCsvMessage::fromPayload($execution->requestPayload);
            $view = $this->reports->find((string) $message->reportId, $message->familyId, $message->requestedByUserId);
            if ($view === null) {
                $this->markDelivered($execution);

                return false;
            }

            $target = $this->resolveTarget($view, $message, $recoveryContext);
            if ($target === null) {
                return false;
            }

            if (!$this->hasFileOutcome($execution, $message, $view)) {
                return $this->deliverFailure($execution, $view, $message, $target);
            }

            return $this->deliverFile($execution, $view, $message, $target);
        } catch (NotFamilyMemberException) {
            $this->markDelivered($execution);

            return false;
        } catch (Throwable $exception) {
            $this->logger->error('Failed to deliver expense report CSV export.', [
                'idempotency_key' => $execution->idempotencyKey,
                'exception_class' => $exception::class,
            ]);

            return false;
        }
    }

    private function isDeliverable(CommandExecution $execution): bool
    {
        return $execution->commandType === ExportExpenseReportCsvMessage::TYPE
            && $execution->deliveredAt === null
            && $execution->status !== CommandExecutionStatus::PENDING;
    }

    private function hasFileOutcome(
        CommandExecution $execution,
        ExportExpenseReportCsvMessage $message,
        ExpenseReportView $view,
    ): bool {
        return $execution->status !== CommandExecutionStatus::FAILED
            && ($execution->outcomePayload['status'] ?? null) === 'ready'
            && $view->status === ExpenseReportStatus::GENERATED
            && $view->revision === $message->reportRevision
            && $view->result !== null;
    }

    private function resolveTarget(
        ExpenseReportView $view,
        ExportExpenseReportCsvMessage $message,
        ?TelegramFamilyMemberContext $recoveryContext,
    ): ?ExpenseReportCsvDeliveryTarget {
        $matchingContext = $this->matchingRecoveryContext($recoveryContext, $message);
        $telegramState = $this->telegramStates->find((string) $message->reportId, (string) $message->requestedByUserId);
        $currentState = $this->currentInteractionState($telegramState, $matchingContext);
        $interaction = ExpenseReportInteractionState::fromUserState($currentState);
        $isCurrentExport = $interaction !== null
            && in_array($interaction->step, [
                ExpenseReportInteractionState::EXPORT_PROCESSING,
                ExpenseReportInteractionState::EXPORT_ERROR,
            ], true)
            && $interaction->sessionId() === (string) $message->reportId
            && $interaction->exportRequestId() === $message->exportRequestId;

        if ($telegramState === null && $matchingContext !== null) {
            $telegramState = $this->presenter->createRecoveryDeliveryState($view, $matchingContext);
        }
        if ($telegramState === null && $matchingContext === null) {
            return null;
        }
        $chatId = $telegramState !== null
            ? $telegramState->chatId
            : $matchingContext->chatId;

        $canUpdateCard = $telegramState !== null && (
            $isCurrentExport
            || ($matchingContext !== null && (
                $currentState === null
                || ($interaction !== null && $interaction->sessionId() === (string) $message->reportId)
            ))
        );

        return new ExpenseReportCsvDeliveryTarget(
            $telegramState,
            $currentState,
            $chatId,
            $telegramState !== null ? $telegramState->language : $matchingContext->language,
            $isCurrentExport ? $interaction->returnPage() : 0,
            $isCurrentExport,
            $canUpdateCard,
        );
    }

    private function currentInteractionState(
        ?ExpenseReportTelegramState $telegramState,
        ?TelegramFamilyMemberContext $matchingContext,
    ): ?UserInteractionState {
        if ($telegramState !== null) {
            return $this->interactionStates->get($telegramState->telegramUserId);
        }

        return $matchingContext === null
            ? null
            : $this->interactionStates->get($matchingContext->telegramUserId);
    }

    private function matchingRecoveryContext(
        ?TelegramFamilyMemberContext $context,
        ExportExpenseReportCsvMessage $message,
    ): ?TelegramFamilyMemberContext {
        if (
            $context === null
            || !$context->activeFamily->familyId->equals($message->familyId)
            || !$context->user->getId()->equals($message->requestedByUserId)
        ) {
            return null;
        }

        return $context;
    }

    private function deliverFile(
        CommandExecution $execution,
        ExpenseReportView $view,
        ExportExpenseReportCsvMessage $message,
        ExpenseReportCsvDeliveryTarget $target,
    ): bool {
        if ($view->result === null) {
            throw new UnexpectedValueException('Generated expense report has no result for CSV export.');
        }

        $filename = sprintf(
            'expense-report-%s-%s.csv',
            $view->periodStart->format('Y-m-d'),
            $view->periodEnd->format('Y-m-d'),
        );
        $contents = $this->csvExporter->export($view->result);
        $response = $this->telegram->sendDocument($target->chatId, $filename, $contents);
        if (($response['ok'] ?? false) !== true) {
            $this->logger->warning('Telegram did not accept an expense report CSV export.', [
                'idempotency_key' => $execution->idempotencyKey,
            ]);
            if ($target->canUpdateCard && $target->telegramState !== null) {
                $this->showFailureCard($view, $message, $target, true);
            } else {
                $this->sendFailureNotice($target);
            }

            return false;
        }

        $this->markDelivered($execution);
        if ($target->canUpdateCard && $target->telegramState !== null) {
            $this->restoreReportCard($view, $target);
        }

        return true;
    }

    private function deliverFailure(
        CommandExecution $execution,
        ExpenseReportView $view,
        ExportExpenseReportCsvMessage $message,
        ExpenseReportCsvDeliveryTarget $target,
    ): bool {
        $retryable = $execution->status === CommandExecutionStatus::FAILED
            && $view->status === ExpenseReportStatus::GENERATED
            && $view->revision === $message->reportRevision
            && $view->result !== null;
        if ($target->canUpdateCard && $target->telegramState !== null) {
            $this->showFailureCard($view, $message, $target, $retryable);
        } else {
            $this->sendFailureNotice($target);
        }
        $this->markDelivered($execution);

        return true;
    }

    private function showFailureCard(
        ExpenseReportView $view,
        ExportExpenseReportCsvMessage $message,
        ExpenseReportCsvDeliveryTarget $target,
        bool $retryable,
    ): void {
        $telegramState = $target->telegramState;
        if ($telegramState === null) {
            throw new UnexpectedValueException('CSV export failure has no Telegram state to update.');
        }

        $session = $this->presenter->presentForDelivery($view, $telegramState, $target->interactionState);
        $messageId = $this->resultScreen->showExportFailure(
            $session,
            $target->returnPage,
            $telegramState->progressMessageId,
            $retryable,
        );
        $this->presenter->saveDeliveryInteraction(
            $telegramState,
            $session,
            ExpenseReportInteractionState::EXPORT_ERROR,
            $messageId,
            ['return_page' => $target->returnPage, 'export_request_id' => $message->exportRequestId],
        );
    }

    private function sendFailureNotice(ExpenseReportCsvDeliveryTarget $target): void
    {
        $response = $this->telegram->sendMessage(
            $target->chatId,
            $this->translator->trans('expense.report.export_failed', [], null, $target->language),
        );
        if (($response['ok'] ?? false) !== true) {
            throw new \RuntimeException('Unable to deliver the expense report CSV export failure notice.');
        }
    }

    private function restoreReportCard(ExpenseReportView $view, ExpenseReportCsvDeliveryTarget $target): void
    {
        $telegramState = $target->telegramState;
        if ($telegramState === null) {
            throw new UnexpectedValueException('CSV export has no Telegram state for report-card recovery.');
        }

        $session = $this->presenter->presentForDelivery($view, $telegramState, $target->interactionState);
        if ($session->result === null) {
            throw new UnexpectedValueException('Generated expense report has no result for delivery.');
        }

        $messageId = $this->resultScreen->showReport(
            $session,
            $session->result,
            $target->returnPage,
            $telegramState->progressMessageId,
        );
        $this->presenter->saveDeliveryInteraction(
            $telegramState,
            $session,
            ExpenseReportInteractionState::RESULT,
            $messageId,
            ['page' => $target->returnPage],
        );
    }

    private function markDelivered(CommandExecution $execution): void
    {
        $this->executions->markDelivered($execution->idempotencyKey, $this->clock->now());
    }
}
