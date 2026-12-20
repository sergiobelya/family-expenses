<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Application\Pagination\PaginationPage;
use App\Core\Application\Pagination\StalePaginationCursorException;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\Query\ExpenseHistoryFilters;
use App\Expense\Application\Result\ExpenseHistoryItem;
use App\Expense\Application\Query\GetExpenseHistoryQuery;
use App\Expense\Application\Query\SearchExpensesQuery;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use UnexpectedValueException;

final readonly class ExpenseHistoryPageRenderer
{
    public const int PAGE_SIZE = 8;

    public function __construct(
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private ExpenseHistoryScreen $screen,
        private ExpenseHistoryInteractionStateRepository $stateRepository,
    ) {}

    public function render(
        TelegramFamilyMemberContext $context,
        ?string $cursor,
        ExpenseHistoryFilters $filters,
        ?int $messageId,
        ?string $noticeKey = null,
    ): int {
        $page = $this->loadPage($context, $cursor, $filters);
        return $this->renderPage($context, $page, $filters, $messageId, $cursor, $noticeKey);
    }

    public function renderAfterDeletion(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        string $noticeKey,
    ): int {
        $cursor = $state->currentCursor;
        try {
            $page = $this->loadPage($context, $cursor, $state->filters);
        } catch (StalePaginationCursorException) {
            return $this->render($context, null, $state->filters, $state->cardMessageId, $noticeKey);
        }

        if ($page->items === []) {
            $fallbackCursor = $state->previousCursor ?? $state->nextCursor;
            if ($fallbackCursor !== null) {
                $cursor = $fallbackCursor;
                try {
                    $page = $this->loadPage($context, $cursor, $state->filters);
                } catch (StalePaginationCursorException) {
                    return $this->render($context, null, $state->filters, $state->cardMessageId, $noticeKey);
                }
            }
        }

        return $this->renderPage($context, $page, $state->filters, $state->cardMessageId, $cursor, $noticeKey);
    }

    /**
     * @param PaginationPage<ExpenseHistoryItem> $page
     */
    private function renderPage(
        TelegramFamilyMemberContext $context,
        PaginationPage $page,
        ExpenseHistoryFilters $filters,
        ?int $messageId,
        ?string $cursor,
        ?string $noticeKey,
    ): int {
        $cardMessageId = $this->screen->render($context, $page, $filters, $messageId, $noticeKey);
        $state = ExpenseHistoryInteractionState::forPage(
            $context->activeFamily->familyId,
            $context->chatId,
            $cardMessageId,
            $page,
            $filters,
            $cursor,
        );
        $this->stateRepository->save($context->telegramUserId, $state);

        return $cardMessageId;
    }

    public function renderAccessNotice(
        TelegramFamilyMemberContext $context,
        int $messageId,
        string $noticeKey,
    ): int {
        $cardMessageId = $this->screen->renderAccessNotice($context, $messageId, $noticeKey);
        $page = new PaginationPage([], 1, self::PAGE_SIZE, false, false, null, null, null);
        $state = ExpenseHistoryInteractionState::forPage(
            $context->activeFamily->familyId,
            $context->chatId,
            $cardMessageId,
            $page,
            new ExpenseHistoryFilters(),
        );
        $this->stateRepository->save($context->telegramUserId, $state);

        return $cardMessageId;
    }

    /**
     * @return PaginationPage<ExpenseHistoryItem>
     */
    private function loadPage(
        TelegramFamilyMemberContext $context,
        ?string $cursor,
        ExpenseHistoryFilters $filters,
    ): PaginationPage {
        $page = $filters->isActive()
            ? $this->searchPage($context, $filters, $cursor)
            : $this->historyPage($context, $cursor);
        if (!$page instanceof PaginationPage) {
            throw new UnexpectedValueException('The expense history query must return a paginated result.');
        }

        /** @var PaginationPage<ExpenseHistoryItem> $page */
        return $page;
    }

    private function historyPage(TelegramFamilyMemberContext $context, ?string $cursor): mixed
    {
        return $this->messageBusDispatcher->dispatchQuery(new GetExpenseHistoryQuery(
            familyId: $context->activeFamily->familyId,
            requestedByUserId: $context->user->getId(),
            pageSize: self::PAGE_SIZE,
            cursorToken: $cursor,
        ));
    }

    private function searchPage(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryFilters $filters,
        ?string $cursor,
    ): mixed {
        return $this->messageBusDispatcher->dispatchQuery(new SearchExpensesQuery(
            familyId: $context->activeFamily->familyId,
            requestedByUserId: $context->user->getId(),
            pageSize: self::PAGE_SIZE,
            cursorToken: $cursor,
            storeIds: $filters->storeIds,
            categoryIds: $filters->categoryIds,
            purchaseDateFrom: $filters->purchaseDateFrom,
            purchaseDateTo: $filters->purchaseDateTo,
            amountFromMinorUnits: $filters->amountFromMinorUnits,
            amountToMinorUnits: $filters->amountToMinorUnits,
            currency: $filters->hasAmountRange() ? $filters->currency : null,
        ));
    }

}
