<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Application\Pagination\StalePaginationCursorException;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Infrastructure\Persistence\Redis\UserInteractionState;
use App\Expense\Application\Query\ExpenseHistoryFilters;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\FamilyContextFlowHandlerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseHistoryFlowHandler implements FamilyContextFlowHandlerInterface
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private ExpenseHistoryPageRenderer $pageRenderer,
        private ParseExpenseHistoryCallback $parseExpenseHistoryCallback,
        private ExpenseHistoryDetailsHandler $detailsHandler,
        private ExpenseEditHandlerInterface $editHandler,
        private ExpenseDeleteHandlerInterface $deleteHandler,
        private ExpenseHistoryFilterHandlerInterface $filterHandler,
        private TranslatorInterface $translator,
    ) {}

    #[\Override]
    public function supports(
        TelegramUpdate $update,
        TelegramUserContext $context,
        ?UserInteractionState $state = null,
    ): bool {
        if (($update->callbackQueryId !== null && str_starts_with(
            $update->callbackData ?? '',
            CallbackActions::EXPENSE_HISTORY_PREFIX,
        )) || $this->isHistoryCommand($update, $context)) {
            return true;
        }

        $historyState = ExpenseHistoryInteractionState::fromUserState($state);
        if (
            !$context instanceof TelegramFamilyMemberContext
            || $update->text === null
            || str_starts_with(trim($update->text), '/')
            || $historyState === null
            || (!$historyState->view->awaitsTextInput() && !$historyState->editSession?->view->awaitsTextInput())
            || !$historyState->familyId->equals($context->activeFamily->familyId)
            || $historyState->chatId !== $context->chatId
        ) {
            return false;
        }

        return true;
    }

    #[\Override]
    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?UserInteractionState $state = null,
    ): void {
        $historyState = ExpenseHistoryInteractionState::fromUserState($state);
        $stateBelongsToAnotherFlow = $state !== null
            && $state->flow !== ExpenseHistoryInteractionState::FLOW;

        if ($update->isCallbackQuery()) {
            $this->handleCallback($update, $context, $historyState, $stateBelongsToAnotherFlow);

            return;
        }

        if ($this->isHistoryCommand($update, $context)) {
            $this->showFirstPage($context, null, new ExpenseHistoryFilters());

            return;
        }

        if ($historyState !== null && $historyState->view->awaitsTextInput()) {
            $this->filterHandler->handleText($update, $context, $historyState);
            return;
        }
        if ($historyState?->editSession !== null && $historyState->editSession->view->awaitsTextInput()) {
            $this->editHandler->handleText($update, $context, $historyState);
            return;
        }

        $this->showFirstPage($context, null, new ExpenseHistoryFilters());
    }

    private function handleCallback(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?ExpenseHistoryInteractionState $state,
        bool $stateBelongsToAnotherFlow,
    ): void {
        if ($this->editHandler->supportsCallback($update->callbackData)) {
            $this->editHandler->handleCallback($update, $context, $state);

            return;
        }

        $callback = ($this->parseExpenseHistoryCallback)($update->callbackData);
        if ($callback === null) {
            $this->handleStaleCallback($update, $context, $state, $stateBelongsToAnotherFlow);

            return;
        }

        if ($this->filterHandler->supports($callback->action)) {
            $this->filterHandler->handleCallback(
                $update,
                $context,
                $callback,
                $state,
            );

            return;
        }

        if ($callback->action === ExpenseHistoryAction::CLEAR_FILTERS) {
            $this->clearFilters($update, $context, $state, $stateBelongsToAnotherFlow);

            return;
        }

        if ($callback->action === ExpenseHistoryAction::OPEN) {
            $this->openExpense($update, $context, $callback->expenseId, $state, $stateBelongsToAnotherFlow);

            return;
        }
        if ($callback->action === ExpenseHistoryAction::BACK) {
            $this->detailsHandler->handleBack($update, $context, $state);

            return;
        }
        if ($callback->action === ExpenseHistoryAction::EDIT && $callback->expenseId !== null) {
            $this->editHandler->start($update, $context, $callback->expenseId, $state);

            return;
        }
        if ($callback->action === ExpenseHistoryAction::DELETE
            && $callback->expenseId !== null) {
            $this->deleteHandler->start(
                $update,
                $context,
                $callback->expenseId,
                $state,
                $stateBelongsToAnotherFlow,
            );

            return;
        }
        if (
            $callback->action === ExpenseHistoryAction::DELETE_CONFIRM
            || $callback->action === ExpenseHistoryAction::DELETE_KEEP
        ) {
            $this->deleteHandler->handleCallback($update, $context, $callback, $state, $stateBelongsToAnotherFlow);

            return;
        }

        $this->navigate($update, $context, $callback, $state, $stateBelongsToAnotherFlow);
    }

    private function navigate(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryCallback $callback,
        ?ExpenseHistoryInteractionState $state,
        bool $stateBelongsToAnotherFlow,
    ): void {
        $cursor = $callback->cursor;
        $messageId = $update->callbackMessageId;
        if (
            $state === null
            || $state->view !== ExpenseHistoryView::PAGE
            || $messageId === null
            || $cursor === null
            || !$state->isForCard($context->activeFamily->familyId, $context->chatId, $messageId)
            || !$state->matchesCursor($callback->action, $cursor)
        ) {
            $this->handleStaleCallback($update, $context, $state, $stateBelongsToAnotherFlow);

            return;
        }

        $this->renderNavigationPage($update, $context, $state, $cursor, $messageId);
    }

    private function renderNavigationPage(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        string $cursor,
        int $messageId,
    ): void {
        try {
            $this->pageRenderer->render($context, $cursor, $state->filters, $messageId);
        } catch (StalePaginationCursorException) {
            $this->answer(
                $update,
                $this->trans('expense.history.cursor_expired', $context),
                true,
            );
            $this->showFirstPage(
                $context,
                $messageId,
                $state->filters,
                'expense.history.cursor_expired',
            );

            return;
        }

        $this->answer($update);
    }

    private function openExpense(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?ExpenseId $expenseId,
        ?ExpenseHistoryInteractionState $state,
        bool $stateBelongsToAnotherFlow,
    ): void {
        $messageId = $update->callbackMessageId;
        if (
            $expenseId === null
            || $state === null
            || $state->view !== ExpenseHistoryView::PAGE
            || $messageId === null
            || !$state->isForCard($context->activeFamily->familyId, $context->chatId, $messageId)
            || !$state->containsExpense($expenseId)
        ) {
            $this->handleStaleCallback($update, $context, $state, $stateBelongsToAnotherFlow);

            return;
        }

        $this->answer($update);
        $this->detailsHandler->openFromHistory($context, $expenseId, $state, $messageId);
    }

    private function clearFilters(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?ExpenseHistoryInteractionState $state,
        bool $stateBelongsToAnotherFlow,
    ): void {
        $messageId = $update->callbackMessageId;
        if (
            $state === null
            || $state->view !== ExpenseHistoryView::PAGE
            || $messageId === null
            || !$state->isForCard($context->activeFamily->familyId, $context->chatId, $messageId)
        ) {
            $this->handleStaleCallback($update, $context, $state, $stateBelongsToAnotherFlow);

            return;
        }

        $this->answer($update);
        $this->showFirstPage($context, $messageId, new ExpenseHistoryFilters());
    }

    private function handleStaleCallback(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?ExpenseHistoryInteractionState $state = null,
        bool $stateBelongsToAnotherFlow = false,
    ): void {
        $this->answer($update, $this->trans('expense.history.stale_action', $context), true);

        $messageId = $update->callbackMessageId;
        if ($messageId === null) {
            return;
        }

        if ($state === null && $stateBelongsToAnotherFlow) {
            return;
        }

        if (
            $state !== null
            && $state->familyId->equals($context->activeFamily->familyId)
            && ($state->chatId !== $context->chatId || $state->cardMessageId !== $messageId)
        ) {
            return;
        }

        $filters = $state !== null
            && $state->familyId->equals($context->activeFamily->familyId)
            && $state->chatId === $context->chatId
            ? $state->filters
            : new ExpenseHistoryFilters();
        $this->showFirstPage($context, $messageId, $filters, 'expense.history.stale_action');
    }

    private function showFirstPage(
        TelegramFamilyMemberContext $context,
        ?int $messageId,
        ExpenseHistoryFilters $filters,
        ?string $noticeKey = null,
    ): void {
        $this->pageRenderer->render($context, null, $filters, $messageId, $noticeKey);
    }

    private function isHistoryCommand(TelegramUpdate $update, TelegramUserContext $context): bool
    {
        return $update->text === '/history'
            || $update->text === $this->translator->trans('main_menu.history', [], null, $context->language);
    }

    private function answer(TelegramUpdate $update, ?string $text = null, bool $showAlert = false): void
    {
        if ($update->callbackQueryId === null) {
            return;
        }

        $this->telegramClient->answerCallbackQuery($update->callbackQueryId, $text, $showAlert);
    }

    private function trans(string $key, TelegramFamilyMemberContext $context): string
    {
        return $this->translator->trans($key, [], null, $context->language);
    }
}
