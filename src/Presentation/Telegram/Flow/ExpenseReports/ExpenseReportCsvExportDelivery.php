<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Interaction\UserInteractionStateRepositoryInterface;
use App\Reporting\Application\Api\ExpenseReportCsvExportServiceInterface;
use App\Reporting\Application\Api\ExpenseReportServiceInterface;
use App\Reporting\Application\Message\ExportExpenseReportCsvMessage;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;

final readonly class ExpenseReportCsvExportDelivery implements ExpenseReportCsvExportDeliveryInterface
{
    public function __construct(
        private CommandExecutionStoreInterface $executions,
        private ExpenseReportCsvExportServiceInterface $exports,
        private ExpenseReportServiceInterface $reports,
        private UserInteractionStateRepositoryInterface $interactionStates,
        private ExpenseReportSessionPresenterInterface $presenter,
        private ExpenseReportResultScreen $resultScreen,
        private ExpenseReportCsvExportOutcomeDelivery $outcomeDelivery,
    ) {}

    #[\Override]
    public function deliverByIdempotencyKey(string $idempotencyKey): void
    {
        $execution = $this->executions->findByIdempotencyKey($idempotencyKey);
        if ($execution !== null) {
            $this->outcomeDelivery->deliver($execution);
        }
    }

    #[\Override]
    public function deliverPendingForUser(TelegramFamilyMemberContext $context): bool
    {
        $currentExport = $this->resumeCurrentExport($context);
        if ($currentExport !== null) {
            return $currentExport;
        }

        foreach ($this->executions->findUndeliveredForCommandAndUserAndFamily(
            ExportExpenseReportCsvMessage::TYPE,
            (string) $context->user->getId(),
            (string) $context->activeFamily->familyId,
        ) as $execution) {
            $this->outcomeDelivery->deliver($execution, $context);

            return true;
        }

        return false;
    }

    #[\Override]
    public function checkStatus(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ExpenseReportInteractionState $state,
        int $messageId,
    ): void {
        $reportId = $state->sessionId();
        $requestId = $state->exportRequestId();
        if ($reportId === null || $requestId === null || $reportId !== $session->id) {
            return;
        }

        $this->exports->request(
            $session->id,
            $session->familyId,
            $session->requestedByUserId,
            $session->revision,
            $requestId,
        );
        $execution = $this->findExecution($reportId, $requestId);
        if ($execution === null || $execution->status === CommandExecutionStatus::PENDING) {
            $this->showProgress($context, $session, $state, $requestId, $messageId);

            return;
        }

        $this->outcomeDelivery->deliver($execution, $context);
    }

    #[\Override]
    public function retry(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ExpenseReportInteractionState $state,
        int $messageId,
    ): void {
        $reportId = $state->sessionId();
        $requestId = $state->exportRequestId();
        if (
            $state->step !== ExpenseReportInteractionState::EXPORT_ERROR
            || $reportId === null
            || $requestId === null
            || $reportId !== $session->id
        ) {
            return;
        }

        $execution = $this->findExecution($reportId, $requestId);
        if ($execution !== null && $execution->deliveredAt === null) {
            $this->retryExistingExport($execution, $context, $session, $state, $requestId, $messageId);

            return;
        }

        $this->startExport($context, $session, $state, bin2hex(random_bytes(16)), $messageId);
    }

    private function retryExistingExport(
        CommandExecution $execution,
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ExpenseReportInteractionState $state,
        string $requestId,
        int $messageId,
    ): void {
        if ($execution->status !== CommandExecutionStatus::PENDING) {
            $this->outcomeDelivery->deliver($execution, $context);

            return;
        }

        $this->startExport($context, $session, $state, $requestId, $messageId);
    }

    private function startExport(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ExpenseReportInteractionState $state,
        string $requestId,
        int $messageId,
    ): void {
        $this->showProgress($context, $session, $state, $requestId, $messageId);
        $this->exports->request(
            $session->id,
            $session->familyId,
            $session->requestedByUserId,
            $session->revision,
            $requestId,
        );
    }

    private function resumeCurrentExport(TelegramFamilyMemberContext $context): ?bool
    {
        $interactionState = $this->interactionStates->get($context->telegramUserId);
        $state = ExpenseReportInteractionState::fromUserState($interactionState);
        if (
            $state === null
            || !in_array($state->step, [
                ExpenseReportInteractionState::EXPORT_PROCESSING,
                ExpenseReportInteractionState::EXPORT_ERROR,
            ], true)
        ) {
            return null;
        }

        $reportId = $state->sessionId();
        $requestId = $state->exportRequestId();
        if ($reportId === null || $requestId === null) {
            return null;
        }

        $report = $this->reports->find($reportId, $context->activeFamily->familyId, $context->user->getId());
        if (
            $report === null
            || $report->status !== ExpenseReportStatus::GENERATED
            || $report->revision !== ($interactionState?->data['report_revision'] ?? null)
        ) {
            return null;
        }

        $this->exports->request(
            $reportId,
            $context->activeFamily->familyId,
            $context->user->getId(),
            $report->revision,
            $requestId,
        );
        $execution = $this->findExecution($reportId, $requestId);
        if ($execution !== null && $execution->status !== CommandExecutionStatus::PENDING) {
            $this->outcomeDelivery->deliver($execution, $context);
        }

        return true;
    }

    private function findExecution(string $reportId, string $requestId): ?CommandExecution
    {
        return $this->executions->findByIdempotencyKey(ExportExpenseReportCsvMessage::idempotencyKeyFor(
            ExpenseReportId::fromString($reportId),
            $requestId,
        ));
    }

    private function showProgress(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ExpenseReportInteractionState $state,
        string $requestId,
        int $messageId,
    ): void {
        $progressMessageId = $this->resultScreen->showExportProgress($session, $state->returnPage(), $messageId);
        $this->presenter->saveInteraction(
            $context,
            $session,
            ExpenseReportInteractionState::EXPORT_PROCESSING,
            $progressMessageId,
            ['return_page' => $state->returnPage(), 'export_request_id' => $requestId],
        );
    }
}
