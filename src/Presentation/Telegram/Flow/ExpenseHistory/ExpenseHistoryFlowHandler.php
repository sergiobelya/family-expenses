<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Application\Pagination\PaginationPage;
use App\Core\Application\Pagination\StalePaginationCursorException;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\Query\ExpenseHistoryFilters;
use App\Expense\Application\Query\ExpenseHistoryItem;
use App\Expense\Application\Query\GetExpenseHistoryQuery;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\FamilyContextFlowHandlerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use UnexpectedValueException;

final readonly class ExpenseHistoryFlowHandler implements FamilyContextFlowHandlerInterface
{
    private const int PAGE_SIZE = 8;

    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private ExpenseHistoryScreen $screen,
        private ParseExpenseHistoryCallback $parseExpenseHistoryCallback,
        private ExpenseHistoryInteractionStateRepository $stateRepository,
        private TranslatorInterface $translator,
    ) {}

    #[\Override]
    public function supports(TelegramUpdate $update, TelegramUserContext $context): bool
    {
        if ($update->callbackQueryId !== null && str_starts_with(
            $update->callbackData ?? '',
            CallbackActions::EXPENSE_HISTORY_PREFIX,
        )) {
            return true;
        }

        return $update->text === '/history'
            || $update->text === $this->translator->trans('main_menu.history', [], null, $context->language);
    }

    #[\Override]
    public function handle(TelegramUpdate $update, TelegramFamilyMemberContext $context): void
    {
        if ($update->isCallbackQuery()) {
            $this->handleCallback($update, $context);

            return;
        }

        $this->showFirstPage($context, null, new ExpenseHistoryFilters());
    }

    private function handleCallback(TelegramUpdate $update, TelegramFamilyMemberContext $context): void
    {
        $callback = ($this->parseExpenseHistoryCallback)($update->callbackData);
        if ($callback === null) {
            $this->handleStaleCallback(
                $update,
                $context,
                $this->stateRepository->get($context->telegramUserId),
            );

            return;
        }

        if ($callback->action === ExpenseHistoryAction::FILTERS) {
            $this->openFilters($update, $context);

            return;
        }

        if ($callback->action === ExpenseHistoryAction::CLEAR_FILTERS) {
            $this->clearFilters($update, $context);

            return;
        }

        if ($callback->action === ExpenseHistoryAction::OPEN) {
            $this->openExpense($update, $context, $callback->expenseId);

            return;
        }

        $this->navigate($update, $context, $callback);
    }

    private function navigate(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryCallback $callback,
    ): void {
        $state = $this->stateRepository->get($context->telegramUserId);
        $cursor = $callback->cursor;
        $messageId = $update->callbackMessageId;
        if (
            $state === null
            || $messageId === null
            || $cursor === null
            || !$state->isForCard($context->activeFamily->getId(), $context->chatId, $messageId)
            || !$state->matchesCursor($callback->action, $cursor)
        ) {
            $this->handleStaleCallback($update, $context, $state);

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
            $page = $this->loadPage($context, $cursor);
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
        $this->renderPage($context, $page, $state->filters, $messageId);
    }

    private function openExpense(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?ExpenseId $expenseId,
    ): void {
        $state = $this->stateRepository->get($context->telegramUserId);
        $messageId = $update->callbackMessageId;
        if (
            $expenseId === null
            || $state === null
            || $messageId === null
            || !$state->isForCard($context->activeFamily->getId(), $context->chatId, $messageId)
            || !$state->containsExpense($expenseId)
        ) {
            $this->handleStaleCallback($update, $context, $state);

            return;
        }

        $this->answer(
            $update,
            $this->trans('expense.history.details_coming_soon', $context),
            true,
        );
    }

    private function clearFilters(TelegramUpdate $update, TelegramFamilyMemberContext $context): void
    {
        $state = $this->stateRepository->get($context->telegramUserId);
        $messageId = $update->callbackMessageId;
        if (
            $state === null
            || $messageId === null
            || !$state->isForCard($context->activeFamily->getId(), $context->chatId, $messageId)
        ) {
            $this->handleStaleCallback($update, $context, $state);

            return;
        }

        $this->answer($update);
        $this->showFirstPage($context, $messageId, new ExpenseHistoryFilters());
    }

    private function openFilters(TelegramUpdate $update, TelegramFamilyMemberContext $context): void
    {
        $state = $this->stateRepository->get($context->telegramUserId);
        $messageId = $update->callbackMessageId;
        if (
            $state === null
            || $messageId === null
            || !$state->isForCard($context->activeFamily->getId(), $context->chatId, $messageId)
        ) {
            $this->handleStaleCallback($update, $context, $state);

            return;
        }

        $this->answer($update, $this->trans('expense.history.filters_coming_soon', $context), true);
    }

    private function handleStaleCallback(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?ExpenseHistoryInteractionState $state = null,
    ): void {
        $this->answer($update, $this->trans('expense.history.stale_action', $context), true);

        $messageId = $update->callbackMessageId;
        if ($messageId === null) {
            return;
        }

        if (
            $state === null
            && $this->stateRepository->belongsToAnotherFlow($context->telegramUserId)
        ) {
            return;
        }

        if (
            $state !== null
            && $state->familyId->equals($context->activeFamily->getId())
            && ($state->chatId !== $context->chatId || $state->cardMessageId !== $messageId)
        ) {
            return;
        }

        $filters = $state !== null
            && $state->familyId->equals($context->activeFamily->getId())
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
        $page = $this->loadPage($context, null);
        $this->renderPage($context, $page, $filters, $messageId, $noticeKey);
    }

    /**
     * @return PaginationPage<ExpenseHistoryItem>
     */
    private function loadPage(TelegramFamilyMemberContext $context, ?string $cursor): PaginationPage
    {
        $page = $this->messageBusDispatcher->dispatchQuery(new GetExpenseHistoryQuery(
            familyId: $context->activeFamily->getId(),
            requestedByUserId: $context->user->getId(),
            pageSize: self::PAGE_SIZE,
            cursorToken: $cursor,
        ));
        if (!$page instanceof PaginationPage) {
            throw new UnexpectedValueException('The expense history query must return a paginated result.');
        }

        /** @var PaginationPage<ExpenseHistoryItem> $page */
        return $page;
    }

    /**
     * @param PaginationPage<ExpenseHistoryItem> $page
     */
    private function renderPage(
        TelegramFamilyMemberContext $context,
        PaginationPage $page,
        ExpenseHistoryFilters $filters,
        ?int $messageId,
        ?string $noticeKey = null,
    ): void {
        $cardMessageId = $this->screen->render($context, $page, $filters, $messageId, $noticeKey);
        $state = ExpenseHistoryInteractionState::forPage(
            $context->activeFamily->getId(),
            $context->chatId,
            $cardMessageId,
            $page,
            $filters,
        );
        $this->stateRepository->save($context->telegramUserId, $state);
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
