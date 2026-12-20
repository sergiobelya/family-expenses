<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Reporting\Application\Session\ExpenseReportGenerationService;
use App\Reporting\Application\Session\ExpenseReportSession;
use App\Reporting\Application\Session\ExpenseReportSessionService;

final readonly class ExpenseReportResultFlow
{
    public function __construct(
        private ExpenseReportSessionService $sessions,
        private ExpenseReportGenerationService $generation,
        private ExpenseReportResultScreen $screen,
        private ExpenseReportSettingsFlow $settingsFlow,
        private ExpenseReportRateChoiceFlow $rateChoiceFlow,
    ) {}

    public function handleCallback(
        string $action,
        ?string $value,
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
    ): bool {
        return match ($action) {
            'pg' => $this->showReportPage($session, $messageId, $value) !== null,
            'rd' => $this->showRateDetails($session, $messageId, $value) !== null,
            'rr' => $this->returnToReport($session, $messageId, $value),
            'ex' => $this->showExportChoices($session, $messageId, $value) !== null,
            'csv', 'xl' => $this->showExportUnavailable($session, $messageId, $value) !== null,
            'cs' => $this->changeSettings($context, $session, $messageId),
            'nr' => $this->startNewReport($context),
            're' => $this->retry($context, $session, $messageId),
            'st' => $this->showProcessing($session),
            default => false,
        };
    }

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
            } else {
                $currentMessageId = $this->showReportPage($session, $currentMessageId, (string) ($state?->page() ?? 0));
            }
            $this->storeProgressMessageId($session, $currentMessageId);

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
            $this->storeProgressMessageId($session, $currentMessageId);

            return true;
        }
        if (
            $state?->step === ExpenseReportInteractionState::PROCESSING
            && $session->generationKey !== null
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
        $this->storeProgressMessageId($session, $messageId);

        return $messageId;
    }

    private function showExportUnavailable(
        ExpenseReportSession $session,
        ?int $messageId,
        ?string $value,
    ): ?int {
        if ($session->result === null) {
            return null;
        }
        $returnPage = $this->pageNumber($value);
        $messageId = $this->screen->showExportUnavailable($session, $returnPage, $messageId);
        $this->storeProgressMessageId($session, $messageId);

        return $messageId;
    }

    private function changeSettings(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ?int $messageId,
    ): bool {
        $this->settingsFlow->render($context, $session, $messageId);

        return true;
    }

    private function startNewReport(TelegramFamilyMemberContext $context): bool
    {
        $this->settingsFlow->start($context);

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
        if ($session->generationKey !== null) {
            $this->generation->enqueueReservedGeneration($session);
        }

        return true;
    }

    private function storeProgressMessageId(ExpenseReportSession $session, ?int $messageId): void
    {
        if ($messageId !== null) {
            $this->sessions->updateProgressMessageId($session, $messageId);
        }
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
