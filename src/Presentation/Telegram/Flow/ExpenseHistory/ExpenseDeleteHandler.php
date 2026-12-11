<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Application\Pagination\StalePaginationCursorException;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\Command\DeleteExpenseCommand;
use App\Expense\Application\Query\ExpenseHistoryFilters;
use App\Expense\Domain\Exception\ExpenseNotAuthorException;
use App\Expense\Domain\Exception\ExpenseNotFoundException;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

final readonly class ExpenseDeleteHandler implements ExpenseDeleteHandlerInterface
{
    private const int PAGE_SIZE = 8;

    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private MessageBusDispatcherInterface $messageBus,
        private ExpenseDetailsPresenter $detailsPresenter,
        private ExpenseDeleteScreen $deleteScreen,
        private ExpenseHistoryPageRenderer $pageRenderer,
        private ExpenseHistoryInteractionStateRepository $stateRepository,
        private TranslatorInterface $translator,
    ) {}

    #[\Override]
    public function start(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseId $expenseId,
        ?ExpenseHistoryInteractionState $state,
        bool $stateBelongsToAnotherFlow,
    ): void {
        $messageId = $update->callbackMessageId;
        if ($update->callbackQueryId === null || $messageId === null || $stateBelongsToAnotherFlow) {
            $this->answer($update, $context, 'expense.history.delete.stale', true);
            return;
        }

        $state ??= $this->stateForExpense($context, $expenseId, $messageId);
        if (!$this->isCurrentExpenseCard($state, $context, $expenseId, $messageId)) {
            $this->answer($update, $context, 'expense.history.delete.stale', true);
            return;
        }

        try {
            $details = $this->detailsPresenter->getDetails($context, $expenseId);
        } catch (NotFamilyMemberException) {
            $this->showAccessLost($update, $context, $messageId);
            return;
        }
        if ($details === null) {
            $this->answer($update, $context, 'expense.history.unavailable', true);
            $this->returnToHistory($context, $state, 'expense.history.unavailable');
            return;
        }
        if (!$details->isAuthor) {
            $this->answer($update, $context, 'expense.not_author', true);
            return;
        }

        $this->answer($update);
        $newMessageId = $this->deleteScreen->render($context, $details, $messageId);
        $this->stateRepository->save(
            $context->telegramUserId,
            $state->withCardMessageId($newMessageId)->withDeleteConfirmation($expenseId),
        );
    }

    #[\Override]
    public function handleCallback(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryCallback $callback,
        ?ExpenseHistoryInteractionState $state,
        bool $stateBelongsToAnotherFlow,
    ): void {
        if ($update->callbackQueryId === null) {
            return;
        }
        $messageId = $update->callbackMessageId;
        $expenseId = $state?->pendingDeleteExpenseId;
        if (
            $stateBelongsToAnotherFlow
            || $state === null
            || $messageId === null
            || $expenseId === null
            || $state->view !== ExpenseHistoryView::DELETE_CONFIRMATION
            || !$state->isForCard($context->activeFamily->familyId, $context->chatId, $messageId)
        ) {
            $this->answer($update, $context, 'expense.history.delete.stale', true);
            return;
        }

        if ($callback->action === ExpenseHistoryAction::DELETE_KEEP) {
            $this->keepExpense($update, $context, $state, $expenseId, $messageId);
            return;
        }
        if ($callback->action === ExpenseHistoryAction::DELETE_CONFIRM) {
            $this->deleteExpense($update, $context, $state, $expenseId, $messageId);
            return;
        }

        $this->answer($update, $context, 'expense.history.delete.stale', true);
    }

    private function deleteExpense(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseId $expenseId,
        int $messageId,
    ): void {
        try {
            $this->messageBus->dispatchCommand(new DeleteExpenseCommand(
                expenseId: $expenseId,
                familyId: $context->activeFamily->familyId,
                userId: $context->user->getId(),
            ));
        } catch (NotFamilyMemberException) {
            $this->showAccessLost($update, $context, $messageId);
            return;
        } catch (ExpenseNotAuthorException) {
            $this->answer($update, $context, 'expense.history.delete.access_lost', true);
            $this->returnToHistory($context, $state, 'expense.history.delete.access_lost');
            return;
        } catch (ExpenseNotFoundException) {
            $this->answer($update, $context, 'expense.history.unavailable', true);
            $this->returnToHistory($context, $state, 'expense.history.unavailable');
            return;
        } catch (Throwable) {
            $this->answer($update, $context, 'expense.history.delete.failed', true);
            return;
        }

        $this->answer($update);
        $this->pageRenderer->renderAfterDeletion($context, $state, 'expense.history.delete.deleted');
    }

    private function keepExpense(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseId $expenseId,
        int $messageId,
    ): void {
        try {
            $detailsMessageId = $this->detailsPresenter->render($context, $expenseId, $messageId);
        } catch (NotFamilyMemberException) {
            $this->showAccessLost($update, $context, $messageId);
            return;
        }
        if ($detailsMessageId === null) {
            $this->answer($update, $context, 'expense.history.unavailable', true);
            $this->returnToHistory($context, $state, 'expense.history.unavailable');
            return;
        }

        $this->answer($update);
        $this->stateRepository->save(
            $context->telegramUserId,
            $state->clearDeleteConfirmation()->withCardMessageId($detailsMessageId),
        );
    }

    private function isCurrentExpenseCard(
        ExpenseHistoryInteractionState $state,
        TelegramFamilyMemberContext $context,
        ExpenseId $expenseId,
        int $messageId,
    ): bool {
        return $state->view === ExpenseHistoryView::PAGE
            && $state->editSession === null
            && $state->containsExpense($expenseId)
            && $state->isForCard($context->activeFamily->familyId, $context->chatId, $messageId);
    }

    private function stateForExpense(
        TelegramFamilyMemberContext $context,
        ExpenseId $expenseId,
        int $messageId,
    ): ExpenseHistoryInteractionState {
        return new ExpenseHistoryInteractionState(
            familyId: $context->activeFamily->familyId,
            chatId: $context->chatId,
            cardMessageId: $messageId,
            pageNumber: 1,
            pageSize: self::PAGE_SIZE,
            previousCursor: null,
            nextCursor: null,
            expenseIds: [$expenseId],
            filters: new ExpenseHistoryFilters(),
        );
    }

    private function showAccessLost(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        int $messageId,
    ): void {
        $this->answer($update, $context, 'expense.history.delete.access_lost', true);
        $this->pageRenderer->renderAccessNotice($context, $messageId, 'expense.history.delete.access_lost');
    }

    private function returnToHistory(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        string $noticeKey,
    ): void {
        try {
            $this->pageRenderer->render(
                $context,
                $state->currentCursor,
                $state->filters,
                $state->cardMessageId,
                $noticeKey,
            );
        } catch (StalePaginationCursorException) {
            $this->pageRenderer->render($context, null, $state->filters, $state->cardMessageId, $noticeKey);
        }
    }

    private function answer(
        TelegramUpdate $update,
        ?TelegramFamilyMemberContext $context = null,
        ?string $key = null,
        bool $showAlert = false,
    ): void {
        if ($update->callbackQueryId === null) {
            return;
        }
        $text = $context === null || $key === null
            ? null
            : $this->translator->trans($key, [], null, $context->language);
        $this->telegramClient->answerCallbackQuery($update->callbackQueryId, $text, $showAlert);
    }
}
