<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Application\Pagination\StalePaginationCursorException;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;

final readonly class ExpenseEditSessionPresenter
{
    public function __construct(
        private ExpenseEditScreen $screen,
        private ExpenseDetailsPresenter $detailsPresenter,
        private ExpenseHistoryPageRenderer $pageRenderer,
        private ExpenseHistoryInteractionStateRepository $stateRepository,
    ) {}

    public function render(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseEditSession $session,
        ?string $notice = null,
        ?string $error = null,
    ): void {
        $messageId = $this->screen->render($context, $session, $state->cardMessageId, $notice, $error);
        $this->stateRepository->save(
            $context->telegramUserId,
            $state->withCardMessageId($messageId)->withEditSession($session),
        );
    }

    public function returnToDetails(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ?string $notice,
    ): void {
        $expenseId = $state->editSession?->expenseId;
        $state = $state->withEditSession(null);
        if ($expenseId === null) {
            $this->returnToHistory($context, $state, 'expense.history.unavailable');
            return;
        }

        $messageId = $this->detailsPresenter->render($context, $expenseId, $state->cardMessageId, $notice);
        if ($messageId === null) {
            $this->returnToHistory($context, $state, 'expense.history.unavailable');
            return;
        }
        $this->stateRepository->save($context->telegramUserId, $state->withCardMessageId($messageId));
    }

    public function returnToHistory(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        string $notice,
    ): void {
        try {
            $this->pageRenderer->render($context, $state->currentCursor, $state->filters, $state->cardMessageId, $notice);
        } catch (StalePaginationCursorException) {
            $this->pageRenderer->render($context, null, $state->filters, $state->cardMessageId, $notice);
        }
    }
}
