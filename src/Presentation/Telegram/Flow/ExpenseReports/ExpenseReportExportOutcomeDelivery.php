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
use App\Presentation\Telegram\Inbox\TelegramChatFenceCoordinatorInterface;
use App\Reporting\Application\Api\ExpenseReportServiceInterface;
use App\Reporting\Application\Export\ExpenseReportCsvExporter;
use App\Reporting\Application\Export\ExpenseReportExportFormat;
use App\Reporting\Application\Export\ExpenseReportXlsxExporterInterface;
use App\Reporting\Application\Message\ExportExpenseReportMessage;
use App\Reporting\Application\Result\ExpenseReportView;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;
use UnexpectedValueException;

final readonly class ExpenseReportExportOutcomeDelivery
{
    public function __construct(
        private CommandExecutionStoreInterface $executions,
        private ExpenseReportServiceInterface $reports,
        private ExpenseReportCsvExporter $csvExporter,
        private ExpenseReportXlsxExporterInterface $xlsxExporter,
        private RedisExpenseReportTelegramStateRepository $telegramStates,
        private UserInteractionStateRepositoryInterface $interactionStates,
        private TelegramChatFenceCoordinatorInterface $chatFenceCoordinator,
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
            $message = ExportExpenseReportMessage::fromPayload($execution->requestPayload, $execution->commandType);
            $view = $this->reports->find((string) $message->reportId, $message->familyId, $message->requestedByUserId);
            if ($view === null) {
                $this->markDelivered($execution);

                return false;
            }

            $storedTelegramState = $this->telegramStates->find(
                (string) $message->reportId,
                (string) $message->requestedByUserId,
            );
            $matchingContext = $this->matchingRecoveryContext($recoveryContext, $message);
            $chatId = $storedTelegramState->chatId ?? $matchingContext?->chatId;
            $telegramUserId = $storedTelegramState->telegramUserId ?? $matchingContext?->telegramUserId;
            if ($chatId === null || $telegramUserId === null) {
                return false;
            }

            $fenceLease = $this->chatFenceCoordinator->tryEnter($chatId, $telegramUserId);
            if ($fenceLease === null) {
                return false;
            }

            try {
                $target = $this->resolveTarget($view, $message, $recoveryContext);
                if ($target === null || $target->chatId !== $fenceLease->fence->resourceId) {
                    return false;
                }

                if (!$this->hasFileOutcome($execution, $message, $view)) {
                    return $this->deliverFailure($execution, $view, $message, $target);
                }

                return $this->deliverFile($execution, $view, $message, $target);
            } finally {
                $this->chatFenceCoordinator->release($fenceLease);
            }
        } catch (NotFamilyMemberException) {
            $this->markDelivered($execution);

            return false;
        } catch (Throwable $exception) {
            $this->logger->error('Failed to deliver expense report export.', [
                'idempotency_key' => $execution->idempotencyKey,
                'format' => $execution->commandType,
                'exception_class' => $exception::class,
            ]);

            return false;
        }
    }

    private function isDeliverable(CommandExecution $execution): bool
    {
        return ExpenseReportExportFormat::tryFromCommandType($execution->commandType) !== null
            && $execution->deliveredAt === null
            && $execution->status !== CommandExecutionStatus::PENDING;
    }

    private function hasFileOutcome(
        CommandExecution $execution,
        ExportExpenseReportMessage $message,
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
        ExportExpenseReportMessage $message,
        ?TelegramFamilyMemberContext $recoveryContext,
    ): ?ExpenseReportExportDeliveryTarget {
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
            && $interaction->exportRequestId() === $message->exportRequestId
            && $interaction->exportFormat() === $message->format;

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

        return new ExpenseReportExportDeliveryTarget(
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
        ExportExpenseReportMessage $message,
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
        ExportExpenseReportMessage $message,
        ExpenseReportExportDeliveryTarget $target,
    ): bool {
        if ($view->result === null) {
            throw new UnexpectedValueException('Generated expense report has no result for export.');
        }

        $filename = sprintf(
            'expense-report-%s-%s.%s',
            $view->periodStart->format('Y-m-d'),
            $view->periodEnd->format('Y-m-d'),
            $message->format->extension(),
        );
        try {
            $contents = match ($message->format) {
                ExpenseReportExportFormat::CSV => $this->csvExporter->export($view->result),
                ExpenseReportExportFormat::XLSX => $this->xlsxExporter->export($view->result),
            };
        } catch (Throwable $exception) {
            $this->logger->error('Unable to prepare expense report export file.', [
                'idempotency_key' => $execution->idempotencyKey,
                'format' => $message->format->value,
                'exception_class' => $exception::class,
            ]);
            if ($target->canUpdateCard && $target->telegramState !== null) {
                $this->showFailureCard($view, $message, $target, true);
            } else {
                $this->sendFailureNotice($target, $message->format);
            }
            $this->markDelivered($execution);

            return true;
        }

        try {
            $response = $this->telegram->sendDocument($target->chatId, $filename, $contents, $message->format->mimeType());
        } catch (Throwable $exception) {
            return $this->handleDeliveryFailure($execution, $view, $message, $target, $exception);
        }
        if (($response['ok'] ?? false) !== true) {
            return $this->handleDeliveryFailure($execution, $view, $message, $target);
        }

        $this->markDelivered($execution);
        if ($target->canUpdateCard && $target->telegramState !== null) {
            $this->restoreReportCard($view, $target);
        }

        return true;
    }

    private function handleDeliveryFailure(
        CommandExecution $execution,
        ExpenseReportView $view,
        ExportExpenseReportMessage $message,
        ExpenseReportExportDeliveryTarget $target,
        ?Throwable $exception = null,
    ): bool {
        $this->logger->warning('Telegram did not accept an expense report export.', [
            'idempotency_key' => $execution->idempotencyKey,
            'format' => $message->format->value,
            'exception_class' => $exception !== null ? $exception::class : null,
        ]);
        if ($target->canUpdateCard && $target->telegramState !== null) {
            $this->showFailureCard($view, $message, $target, true, true);
        } else {
            $this->sendFailureNotice($target, $message->format, true);
        }

        return false;
    }

    private function deliverFailure(
        CommandExecution $execution,
        ExpenseReportView $view,
        ExportExpenseReportMessage $message,
        ExpenseReportExportDeliveryTarget $target,
    ): bool {
        $retryable = $execution->status === CommandExecutionStatus::FAILED
            && $view->status === ExpenseReportStatus::GENERATED
            && $view->revision === $message->reportRevision
            && $view->result !== null;
        if ($target->canUpdateCard && $target->telegramState !== null) {
            $this->showFailureCard($view, $message, $target, $retryable);
        } else {
            $this->sendFailureNotice($target, $message->format);
        }
        $this->markDelivered($execution);

        return true;
    }

    private function showFailureCard(
        ExpenseReportView $view,
        ExportExpenseReportMessage $message,
        ExpenseReportExportDeliveryTarget $target,
        bool $retryable,
        bool $deliveryFailure = false,
    ): void {
        $telegramState = $target->telegramState;
        if ($telegramState === null) {
            throw new UnexpectedValueException('Export failure has no Telegram state to update.');
        }

        $session = $this->presenter->presentForDelivery($view, $telegramState, $target->interactionState);
        $messageId = $this->resultScreen->showExportFailure(
            $session,
            $target->returnPage,
            $message->format,
            $telegramState->progressMessageId,
            $retryable,
            $deliveryFailure,
        );
        $this->presenter->saveDeliveryInteraction(
            $telegramState,
            $session,
            ExpenseReportInteractionState::EXPORT_ERROR,
            $messageId,
            [
                'return_page' => $target->returnPage,
                'export_request_id' => $message->exportRequestId,
                'export_format' => $message->format->value,
                'export_delivery_failed' => $deliveryFailure,
            ],
        );
    }

    private function sendFailureNotice(
        ExpenseReportExportDeliveryTarget $target,
        ExpenseReportExportFormat $format,
        bool $deliveryFailure = false,
    ): void {
        $messageKey = match ([$format, $deliveryFailure]) {
            [ExpenseReportExportFormat::CSV, false] => 'expense.report.export_failed',
            [ExpenseReportExportFormat::XLSX, false] => 'expense.report.export_xlsx_failed',
            [ExpenseReportExportFormat::CSV, true] => 'expense.report.export_delivery_failed',
            [ExpenseReportExportFormat::XLSX, true] => 'expense.report.export_xlsx_delivery_failed',
        };
        $response = $this->telegram->sendMessage(
            $target->chatId,
            $this->translator->trans(
                $messageKey,
                [],
                null,
                $target->language,
            ),
        );
        if (($response['ok'] ?? false) !== true) {
            throw new \RuntimeException('Unable to deliver the expense report export failure notice.');
        }
    }

    private function restoreReportCard(ExpenseReportView $view, ExpenseReportExportDeliveryTarget $target): void
    {
        $telegramState = $target->telegramState;
        if ($telegramState === null) {
            throw new UnexpectedValueException('Export has no Telegram state for report-card recovery.');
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
