<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Infrastructure\Persistence\Redis\UserInteractionState;
use App\Core\Infrastructure\Persistence\Redis\UserInteractionStateRepository;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Reporting\Application\Session\ExpenseReportSession;
use InvalidArgumentException;

final readonly class ExpenseReportMonthPicker
{
    public function __construct(
        private ExpenseReportPeriodParser $periodParser,
        private ExpenseReportScreen $screen,
        private UserInteractionStateRepository $interactionStates,
    ) {}

    public function open(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        string $step,
    ): void {
        $year = (int) $session->periodStart->format('Y');
        $messageId = $this->show($context, $session, $year, $step, null, $messageId);
        $this->saveState($context, $step, $session, $messageId, ['picker_year' => $year]);
    }

    public function handleCallback(
        string $action,
        ?string $value,
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        ?UserInteractionState $userState,
    ): ?ExpenseReportPeriod {
        $state = ExpenseReportInteractionState::fromUserState($userState);
        if ($state === null || !$this->isPickerStep($state->step)) {
            return null;
        }
        if ($action === 'y') {
            $this->changeYear($context, $session, $messageId, $value, $state);

            return null;
        }
        if ($action !== 'p' || $value === null) {
            return null;
        }

        return $this->selectMonth($context, $session, $messageId, $value, $state);
    }

    public function handleBack(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        ?UserInteractionState $userState,
    ): bool {
        $state = ExpenseReportInteractionState::fromUserState($userState);
        if ($state?->step !== ExpenseReportInteractionState::MONTH_RANGE_END) {
            return false;
        }
        $startMonth = $state->data['range_start'] ?? null;
        if (!is_string($startMonth)) {
            return false;
        }
        $messageId = $this->show(
            $context,
            $session,
            (int) substr($startMonth, 0, 4),
            ExpenseReportInteractionState::MONTH_RANGE_START,
            null,
            $messageId,
        );
        $this->saveState($context, ExpenseReportInteractionState::MONTH_RANGE_START, $session, $messageId, [
            'picker_year' => (int) substr($startMonth, 0, 4),
        ]);

        return true;
    }

    private function selectMonth(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        string $value,
        ExpenseReportInteractionState $state,
    ): ?ExpenseReportPeriod {
        try {
            $month = $this->periodParser->parseMonth($value);
        } catch (InvalidArgumentException) {
            $this->renderError($context, $session, $messageId, $state);

            return null;
        }
        if ($state->step === ExpenseReportInteractionState::MONTH_PICKER) {
            return $month;
        }
        if ($state->step === ExpenseReportInteractionState::MONTH_RANGE_START) {
            $startMonth = $month->start->format('Y-m');
            $messageId = $this->show(
                $context,
                $session,
                (int) $month->start->format('Y'),
                ExpenseReportInteractionState::MONTH_RANGE_END,
                $startMonth,
                $messageId,
            );
            $this->saveState($context, ExpenseReportInteractionState::MONTH_RANGE_END, $session, $messageId, [
                'range_start' => $startMonth,
                'picker_year' => (int) $month->start->format('Y'),
            ]);

            return null;
        }

        $startMonth = $state->data['range_start'] ?? null;
        if (!is_string($startMonth)) {
            $this->open($context, $session, $messageId, ExpenseReportInteractionState::MONTH_RANGE_START);

            return null;
        }
        try {
            return $this->periodParser->parseMonthRange($startMonth . ' to ' . $value);
        } catch (InvalidArgumentException) {
            $this->renderError($context, $session, $messageId, $state);

            return null;
        }
    }

    private function changeYear(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        ?string $value,
        ExpenseReportInteractionState $state,
    ): void {
        if ($value === null || preg_match('/\A\d{4}\z/', $value) !== 1) {
            $this->renderError($context, $session, $messageId, $state);

            return;
        }
        $startMonth = $state->data['range_start'] ?? null;
        $messageId = $this->show(
            $context,
            $session,
            (int) $value,
            $state->step,
            is_string($startMonth) ? $startMonth : null,
            $messageId,
        );
        $this->saveState($context, $state->step, $session, $messageId, is_string($startMonth) ? [
            'range_start' => $startMonth,
            'picker_year' => (int) $value,
        ] : ['picker_year' => (int) $value]);
    }

    private function renderError(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        ExpenseReportInteractionState $state,
    ): void {
        $year = (int) ($state->data['picker_year'] ?? $session->periodStart->format('Y'));
        $startMonth = $state->data['range_start'] ?? null;
        $messageId = $this->show(
            $context,
            $session,
            $year,
            $state->step,
            is_string($startMonth) ? $startMonth : null,
            $messageId,
            'expense.report.invalid_period',
        );
        $this->saveState($context, $state->step, $session, $messageId, is_string($startMonth) ? [
            'range_start' => $startMonth,
            'picker_year' => $year,
        ] : ['picker_year' => $year]);
    }

    private function show(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $year,
        string $step,
        ?string $startMonth,
        ?int $messageId,
        ?string $error = null,
    ): int {
        return $this->screen->showMonthPicker($context, $session, $year, $step, $startMonth, $messageId, $error);
    }

    private function isPickerStep(string $step): bool
    {
        return in_array($step, [
            ExpenseReportInteractionState::MONTH_PICKER,
            ExpenseReportInteractionState::MONTH_RANGE_START,
            ExpenseReportInteractionState::MONTH_RANGE_END,
        ], true);
    }

    /** @param array<string, mixed> $extraData */
    private function saveState(
        TelegramFamilyMemberContext $context,
        string $step,
        ExpenseReportSession $session,
        int $messageId,
        array $extraData = [],
    ): void {
        $this->interactionStates->set(new UserInteractionState(
            $context->telegramUserId,
            ExpenseReportInteractionState::FLOW,
            $step,
            array_merge([
                'session_id' => $session->id,
                'chat_id' => $context->chatId,
                'message_id' => $messageId,
            ], $extraData),
        ));
    }
}
