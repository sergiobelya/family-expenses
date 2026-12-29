<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\TelegramUpdateIdempotencyKey;
use App\Reporting\Application\Command\ExportExpenseReportCommand;
use App\Reporting\Application\Export\ExpenseReportExportFormat;
use App\Reporting\Domain\ValueObject\ExpenseReportId;

final readonly class ExpenseReportResultFlow implements ExpenseReportResultFlowInterface
{
    public function __construct(
        private ExpenseReportOutcomeDeliveryInterface $outcomeDelivery,
        private ExpenseReportSessionPresenter $presenter,
        private ExpenseReportResultScreen $screen,
        private ExpenseReportSettingsFlow $settingsFlow,
        private ExpenseReportRateChoiceFlow $rateChoiceFlow,
        private MessageBusDispatcherInterface $messageBusDispatcher,
    ) {}

    #[\Override]
    public function handleCallback(
        string $action,
        ?string $value,
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        int $updateId,
    ): bool {
        $step = match ($action) {
            'pg', 'rr' => ExpenseReportInteractionState::RESULT,
            'rd' => ExpenseReportInteractionState::RATE_DETAILS,
            'ex' => ExpenseReportInteractionState::EXPORT_CHOICES,
            default => null,
        };
        $handled = match ($action) {
            'pg' => $this->showReportPage($session, $messageId, $value) !== null,
            'rd' => $this->showRateDetails($session, $messageId, $value) !== null,
            'rr' => $this->returnToReport($session, $messageId, $value),
            'ex' => $this->showExportChoices($session, $messageId, $value) !== null,
            'csv' => $this->startExport($context, $session, $messageId, $value, ExpenseReportExportFormat::CSV, $updateId),
            'xl' => $this->startExport($context, $session, $messageId, $value, ExpenseReportExportFormat::XLSX, $updateId),
            'cs' => $this->changeSettings($context, $session, $messageId, $updateId),
            'nr' => $this->startNewReport($context, $updateId),
            're' => $this->retry($context, $session, $messageId),
            'st' => $this->showProcessing($session),
            default => false,
        };
        if ($handled && $step !== null) {
            $this->presenter->saveInteraction(
                $context,
                $session,
                $step,
                $messageId,
                $this->interactionData($action, $value),
            );
        }

        return $handled;
    }

    #[\Override]
    public function renderCurrent(
        ExpenseReportSession $session,
        ?ExpenseReportInteractionState $state,
        ?int $messageId,
    ): bool {
        if ($session->result !== null) {
            $currentMessageId = $messageId ?? $session->progressMessageId;
            if ($state?->step === ExpenseReportInteractionState::RATE_DETAILS) {
                $currentMessageId = $this->showRateDetails($session, $currentMessageId, $state->page() . '-' . $state->returnPage());
            } elseif ($state?->step === ExpenseReportInteractionState::EXPORT_CHOICES) {
                $currentMessageId = $this->showExportChoices($session, $currentMessageId, (string) $state->returnPage());
            } elseif ($state?->step === ExpenseReportInteractionState::EXPORT_PROCESSING) {
                $this->screen->showExportProgress(
                    $session,
                    $state->returnPage(),
                    $state->exportFormat() ?? ExpenseReportExportFormat::CSV,
                    $currentMessageId,
                );
            } elseif ($state?->step === ExpenseReportInteractionState::EXPORT_ERROR) {
                $this->screen->showExportFailure(
                    $session,
                    $state->returnPage(),
                    $state->exportFormat() ?? ExpenseReportExportFormat::CSV,
                    $currentMessageId,
                    deliveryFailure: $state->isExportDeliveryFailure(),
                );
            } else {
                $currentMessageId = $this->showReportPage($session, $currentMessageId, (string) ($state?->page() ?? 0));
            }
            return true;
        }
        if ($state?->step === ExpenseReportInteractionState::OUTCOME_ERROR) {
            $currentMessageId = $this->screen->showFailure(
                $session,
                $messageId,
                $state->messageKey() ?? 'expense.report.generation_failed',
                $state->messageKey() !== 'expense.report.settings_changed',
                $state->hasRateChoices(),
            );
            return true;
        }
        if (
            $state?->step === ExpenseReportInteractionState::PROCESSING
        ) {
            $this->showProcessing($session);

            return true;
        }

        return false;
    }

    private function showReportPage(
        ExpenseReportSession $session,
        ?int $messageId,
        ?string $value,
    ): ?int {
        if ($session->result === null) {
            return null;
        }
        $page = $this->pageNumber($value);
        $messageId = $this->screen->showReport($session, $session->result, $page, $messageId);

        return $messageId;
    }

    private function showRateDetails(
        ExpenseReportSession $session,
        ?int $messageId,
        ?string $value,
    ): ?int {
        if ($session->result === null) {
            return null;
        }
        [$page, $returnPage] = $this->pagePair($value);
        $messageId = $this->screen->showRateDetails($session, $page, $returnPage, $messageId);

        return $messageId;
    }

    private function returnToReport(
        ExpenseReportSession $session,
        ?int $messageId,
        ?string $value,
    ): bool {
        return $this->showReportPage($session, $messageId, $value) !== null;
    }

    private function showExportChoices(
        ExpenseReportSession $session,
        ?int $messageId,
        ?string $value,
    ): ?int {
        if ($session->result === null) {
            return null;
        }
        $returnPage = $this->pageNumber($value);
        $messageId = $this->screen->showExportChoices($session, $returnPage, $messageId);
        return $messageId;
    }

    private function startExport(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        ?string $value,
        ExpenseReportExportFormat $format,
        int $updateId,
    ): bool {
        if ($session->result === null) {
            return false;
        }

        $returnPage = $this->pageNumber($value);
        $requestId = TelegramUpdateIdempotencyKey::tokenForUpdate(
            $updateId,
            'reports.export.' . $format->value,
        );
        $progressMessageId = $this->screen->showExportProgress($session, $returnPage, $format, $messageId);
        $this->presenter->saveInteraction(
            $context,
            $session,
            ExpenseReportInteractionState::EXPORT_PROCESSING,
            $progressMessageId,
            [
                'return_page' => $returnPage,
                'export_request_id' => $requestId,
                'export_format' => $format->value,
            ],
        );
        $this->messageBusDispatcher->dispatchCommand(new ExportExpenseReportCommand(
            $format,
            ExpenseReportId::fromString($session->id),
            $session->familyId,
            $session->requestedByUserId,
            $session->revision,
            $requestId,
        ));

        return true;
    }

    private function changeSettings(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ?int $messageId,
        int $updateId,
    ): bool {
        $this->settingsFlow->startFrom($context, $session, $updateId);

        return true;
    }

    private function startNewReport(TelegramFamilyMemberContext $context, int $updateId): bool
    {
        $this->settingsFlow->start($context, $updateId);

        return true;
    }

    private function retry(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ?int $messageId,
    ): bool {
        $this->rateChoiceFlow->startGeneration($context, $session, $messageId, retry: true);

        return true;
    }

    private function showProcessing(ExpenseReportSession $session): bool
    {
        return $this->outcomeDelivery->deliverCurrent($session);
    }

    /** @return array<string, int> */
    private function interactionData(string $action, ?string $value): array
    {
        if ($action === 'rd') {
            [$page, $returnPage] = $this->pagePair($value);

            return ['page' => $page, 'return_page' => $returnPage];
        }

        $page = $this->pageNumber($value);

        return $action === 'ex' || $action === 'csv' || $action === 'xl' || $action === 'cr'
            ? ['return_page' => $page]
            : ['page' => $page];
    }

    private function pageNumber(?string $value): int
    {
        return $value !== null && preg_match('/\A\d{1,6}\z/', $value) === 1 ? (int) $value : 0;
    }

    /** @return array{int, int} */
    private function pagePair(?string $value): array
    {
        $parts = explode('-', $value ?? '', 2);

        return [$this->pageNumber($parts[0]), $this->pageNumber($parts[1] ?? null)];
    }
}
