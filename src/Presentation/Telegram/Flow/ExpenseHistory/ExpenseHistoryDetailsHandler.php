<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Application\Pagination\StalePaginationCursorException;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Expense\Application\Query\ExpenseHistoryFilters;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseHistoryDetailsHandler implements ExpenseHistoryDetailsOpenerInterface
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private ExpenseDetailsPresenter $detailsPresenter,
        private ExpenseHistoryPageRenderer $pageRenderer,
        private ExpenseHistoryInteractionStateRepository $stateRepository,
        private TranslatorInterface $translator,
    ) {}

    public function openFromHistory(
        TelegramFamilyMemberContext $context,
        ExpenseId $expenseId,
        ExpenseHistoryInteractionState $state,
        int $messageId,
    ): void {
        $newMessageId = $this->detailsPresenter->render($context, $expenseId, $messageId);
        if ($newMessageId === null) {
            $this->renderUnavailable($context, $state, $messageId);
            return;
        }

        $this->stateRepository->save(
            $context->telegramUserId,
            $state->withCardMessageId($newMessageId),
        );
    }

    #[\Override]
    public function openSavedExpense(
        TelegramFamilyMemberContext $context,
        ExpenseId $expenseId,
        ?int $messageId,
    ): void {
        if ($this->detailsPresenter->render($context, $expenseId, $messageId) !== null) {
            return;
        }

        $this->pageRenderer->render(
            $context,
            null,
            new ExpenseHistoryFilters(),
            $messageId,
            'expense.history.unavailable',
        );
    }

    public function handleAuthorAction(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseId $expenseId,
        ExpenseHistoryAction $action,
    ): void {
        if ($update->callbackQueryId === null) {
            return;
        }
        $isAuthor = $this->detailsPresenter->isAuthor($context, $expenseId);
        $this->answerAuthorAction($update, $context, $action, $isAuthor);
        if ($isAuthor === null) {
            $this->renderUnavailableFromState($update, $context);
        }
    }

    public function handleBack(TelegramUpdate $update, TelegramFamilyMemberContext $context): void
    {
        if ($update->callbackQueryId === null) {
            return;
        }
        $this->telegramClient->answerCallbackQuery($update->callbackQueryId);
        $messageId = $update->callbackMessageId;
        if ($messageId === null) {
            return;
        }
        $state = $this->stateRepository->get($context->telegramUserId);
        if ($state !== null && $state->isForCard($context->activeFamily->getId(), $context->chatId, $messageId)) {
            $this->restoreHistoryPage($context, $state, $messageId);
            return;
        }

        $this->pageRenderer->render($context, null, new ExpenseHistoryFilters(), $messageId);
    }

    private function answerAuthorAction(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryAction $action,
        ?bool $isAuthor,
    ): void {
        $messageKey = match (true) {
            $isAuthor === null => 'expense.history.unavailable',
            !$isAuthor => 'expense.not_author',
            $action === ExpenseHistoryAction::EDIT => 'expense.history.edit_coming_soon',
            default => 'expense.history.delete_coming_soon',
        };
        $this->telegramClient->answerCallbackQuery(
            (string) $update->callbackQueryId,
            $this->trans($messageKey, $context),
            true,
        );
    }

    private function renderUnavailableFromState(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
    ): void {
        $state = $this->stateRepository->get($context->telegramUserId);
        $messageId = $update->callbackMessageId;
        if ($messageId === null) {
            return;
        }
        $this->renderUnavailable($context, $state, $messageId);
    }

    private function renderUnavailable(
        TelegramFamilyMemberContext $context,
        ?ExpenseHistoryInteractionState $state,
        int $messageId,
    ): void {
        $filters = new ExpenseHistoryFilters();
        if ($state !== null && $this->stateMatchesFamilyAndChat($state, $context)) {
            $filters = $state->filters;
        }
        $this->pageRenderer->render(
            $context,
            null,
            $filters,
            $messageId,
            'expense.history.unavailable',
        );
    }

    private function restoreHistoryPage(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        int $messageId,
    ): void {
        try {
            $this->pageRenderer->render($context, $state->currentCursor, $state->filters, $messageId);
        } catch (StalePaginationCursorException) {
            $this->pageRenderer->render(
                $context,
                null,
                $state->filters,
                $messageId,
                'expense.history.cursor_expired',
            );
        }
    }

    private function stateMatchesFamilyAndChat(
        ?ExpenseHistoryInteractionState $state,
        TelegramFamilyMemberContext $context,
    ): bool {
        return $state !== null
            && $state->familyId->equals($context->activeFamily->getId())
            && $state->chatId === $context->chatId;
    }

    private function trans(string $key, TelegramFamilyMemberContext $context): string
    {
        return $this->translator->trans($key, [], null, $context->language);
    }
}
