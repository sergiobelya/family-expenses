<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\StoreId;
use App\Expense\Application\Query\ExpenseHistoryFilters;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseHistoryFilterHandler implements ExpenseHistoryFilterHandlerInterface
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private ExpenseHistoryPageRenderer $pageRenderer,
        private ExpenseHistoryFilterScreen $filterScreen,
        private ExpenseHistoryFilterTextHandler $textHandler,
        private ExpenseHistoryFilterCallbackValidator $callbackValidator,
        private ExpenseHistoryFilterStaleCallbackHandler $staleCallbackHandler,
        private ExpenseHistoryFilterOptionValidator $optionValidator,
        private TranslatorInterface $translator,
    ) {}

    #[\Override]
    public function supports(ExpenseHistoryAction $action): bool
    {
        return in_array($action, [
            ExpenseHistoryAction::FILTERS,
            ExpenseHistoryAction::APPLY_FILTERS,
            ExpenseHistoryAction::FILTER_BACK,
            ExpenseHistoryAction::FILTER_STORE,
            ExpenseHistoryAction::FILTER_CATEGORY,
            ExpenseHistoryAction::FILTER_DATE,
            ExpenseHistoryAction::FILTER_AMOUNT,
            ExpenseHistoryAction::FILTER_CURRENCY,
            ExpenseHistoryAction::FILTER_CLEAR_ALL,
            ExpenseHistoryAction::SELECT_STORE,
            ExpenseHistoryAction::SELECT_CATEGORY,
            ExpenseHistoryAction::SELECT_CURRENCY,
            ExpenseHistoryAction::CLEAR_STORE,
            ExpenseHistoryAction::CLEAR_CATEGORY,
            ExpenseHistoryAction::CLEAR_DATE,
            ExpenseHistoryAction::CLEAR_AMOUNT,
            ExpenseHistoryAction::FILTER_PAGE,
        ], true);
    }

    #[\Override]
    public function handleCallback(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryCallback $callback,
        ?ExpenseHistoryInteractionState $state,
    ): void {
        if ($state === null || !$this->callbackValidator->isValid($update, $context, $callback, $state)) {
            $this->staleCallbackHandler->handle($update, $context, $state);
            return;
        }

        $this->answer($update);
        $this->dispatchCallback($update, $context, $callback, $state);
    }

    #[\Override]
    public function handleText(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
    ): void {
        $this->textHandler->handle($update, $context, $state);
    }

    private function dispatchCallback(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryCallback $callback,
        ExpenseHistoryInteractionState $state,
    ): void {
        match ($callback->action) {
            ExpenseHistoryAction::FILTERS => $this->openFilters($context, $state),
            ExpenseHistoryAction::FILTER_STORE => $this->openSelector($context, $state, ExpenseHistoryView::STORE_SELECTOR),
            ExpenseHistoryAction::FILTER_CATEGORY => $this->openSelector($context, $state, ExpenseHistoryView::CATEGORY_SELECTOR),
            ExpenseHistoryAction::FILTER_DATE => $this->openInput($context, $state, ExpenseHistoryView::DATE_INPUT),
            ExpenseHistoryAction::FILTER_AMOUNT => $this->openAmountInput($context, $state),
            ExpenseHistoryAction::FILTER_CURRENCY => $this->openSelector($context, $state, ExpenseHistoryView::CURRENCY_SELECTOR),
            ExpenseHistoryAction::FILTER_CLEAR_ALL => $this->clearAll($context, $state),
            ExpenseHistoryAction::FILTER_BACK => $this->goBack($context, $state),
            ExpenseHistoryAction::SELECT_STORE => $this->selectStore($context, $state, (string) $callback->value),
            ExpenseHistoryAction::SELECT_CATEGORY => $this->selectCategory($context, $state, (string) $callback->value),
            ExpenseHistoryAction::SELECT_CURRENCY => $this->selectCurrency($context, $state, (string) $callback->value),
            ExpenseHistoryAction::CLEAR_STORE => $this->updateSelectorFilters(
                $context,
                $state,
                $this->editingFilters($state)->withStoreIds([]),
            ),
            ExpenseHistoryAction::CLEAR_CATEGORY => $this->updateSelectorFilters(
                $context,
                $state,
                $this->editingFilters($state)->withCategoryIds([]),
            ),
            ExpenseHistoryAction::CLEAR_DATE => $this->clearDate($context, $state),
            ExpenseHistoryAction::CLEAR_AMOUNT => $this->clearAmount($context, $state),
            ExpenseHistoryAction::FILTER_PAGE => $this->changeSelectorPage($context, $state, $callback),
            ExpenseHistoryAction::APPLY_FILTERS => $this->applyFilters($context, $state),
            default => null,
        };
    }

    private function openFilters(TelegramFamilyMemberContext $context, ExpenseHistoryInteractionState $state): void
    {
        $this->render($context, $state->transitionTo(
            ExpenseHistoryView::FILTERS,
            $state->filters,
            editingCurrency: $state->filters->currency ?? (string) $context->activeFamily->getReportingCurrency(),
        ));
    }

    private function openSelector(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseHistoryView $view,
    ): void {
        $this->render($context, $state->transitionTo($view, $this->editingFilters($state), editingCurrency: $state->editingCurrency));
    }

    private function openInput(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseHistoryView $view,
    ): void {
        $this->render($context, $state->transitionTo($view, $this->editingFilters($state), editingCurrency: $state->editingCurrency));
    }

    private function openAmountInput(TelegramFamilyMemberContext $context, ExpenseHistoryInteractionState $state): void
    {
        $filters = $this->editingFilters($state);
        $currency = $filters->currency ?? $state->editingCurrency ?? (string) $context->activeFamily->getReportingCurrency();
        $this->render($context, $state->transitionTo(ExpenseHistoryView::AMOUNT_INPUT, $filters, editingCurrency: $currency));
    }

    private function selectStore(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        string $rawId,
    ): void {
        $id = $this->optionValidator->storeIdIfAvailable($context, $state, $rawId);
        if ($id === null) {
            $this->render($context, $state, $this->trans('expense.history.stale_action', $context));
            return;
        }
        $this->toggleStore($context, $state, $id);
    }

    private function selectCategory(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        string $rawId,
    ): void {
        $id = $this->optionValidator->categoryIdIfAvailable($context, $state, $rawId);
        if ($id === null) {
            $this->render($context, $state, $this->trans('expense.history.stale_action', $context));
            return;
        }
        $this->toggleCategory($context, $state, $id);
    }

    private function selectCurrency(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        string $currency,
    ): void {
        if (!in_array($currency, CurrencyCode::supportedCodes(), true)) {
            $this->render($context, $state, $this->trans('expense.history.stale_action', $context));
            return;
        }
        $filters = $this->editingFilters($state);
        $changed = $state->editingCurrency !== $currency;
        if ($changed) {
            $filters = $filters->withoutAmountRange();
        }
        $this->render($context, $state->transitionTo(
            ExpenseHistoryView::AMOUNT_INPUT,
            $filters,
            editingCurrency: $currency,
        ));
    }

    private function updateFilters(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseHistoryFilters $filters,
    ): void {
        $this->render($context, $state->transitionTo(
            ExpenseHistoryView::FILTERS,
            $filters,
            editingCurrency: $state->editingCurrency,
        ));
    }

    private function toggleStore(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        StoreId $storeId,
    ): void {
        $filters = $this->editingFilters($state);
        $storeIds = $filters->storeIds;
        foreach ($storeIds as $index => $selectedId) {
            if ($selectedId->equals($storeId)) {
                unset($storeIds[$index]);
                $this->updateSelectorFilters($context, $state, $filters->withStoreIds(array_values($storeIds)));
                return;
            }
        }

        $this->updateSelectorFilters($context, $state, $filters->withStoreIds([...$storeIds, $storeId]));
    }

    private function toggleCategory(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        CategoryId $categoryId,
    ): void {
        $filters = $this->editingFilters($state);
        $categoryIds = $filters->categoryIds;
        foreach ($categoryIds as $index => $selectedId) {
            if ($selectedId->equals($categoryId)) {
                unset($categoryIds[$index]);
                $this->updateSelectorFilters($context, $state, $filters->withCategoryIds(array_values($categoryIds)));
                return;
            }
        }

        $this->updateSelectorFilters($context, $state, $filters->withCategoryIds([...$categoryIds, $categoryId]));
    }

    private function updateSelectorFilters(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseHistoryFilters $filters,
    ): void {
        $this->render($context, $state->transitionTo(
            $state->view,
            $filters,
            $state->selectorPage,
            editingCurrency: $state->editingCurrency,
        ));
    }

    private function clearDate(TelegramFamilyMemberContext $context, ExpenseHistoryInteractionState $state): void
    {
        $this->updateFilters($context, $state, $this->editingFilters($state)->withPurchaseDateRange(null, null));
    }

    private function clearAmount(TelegramFamilyMemberContext $context, ExpenseHistoryInteractionState $state): void
    {
        $this->updateFilters($context, $state, $this->editingFilters($state)->withoutAmountRange());
    }

    private function clearAll(TelegramFamilyMemberContext $context, ExpenseHistoryInteractionState $state): void
    {
        $this->render($context, $state->transitionTo(
            ExpenseHistoryView::FILTERS,
            new ExpenseHistoryFilters(),
            editingCurrency: (string) $context->activeFamily->getReportingCurrency(),
        ));
    }

    private function changeSelectorPage(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseHistoryCallback $callback,
    ): void {
        $this->render($context, $state->withSelectorOptions($callback->page ?? 0, []));
    }

    private function applyFilters(TelegramFamilyMemberContext $context, ExpenseHistoryInteractionState $state): void
    {
        $filters = $this->editingFilters($state);
        if (!$filters->hasAmountRange() && $filters->currency !== null) {
            $filters = $filters->withoutAmountRange();
        }
        $this->pageRenderer->render($context, null, $filters, $state->cardMessageId);
    }

    private function goBack(TelegramFamilyMemberContext $context, ExpenseHistoryInteractionState $state): void
    {
        if ($state->view === ExpenseHistoryView::CURRENCY_SELECTOR) {
            $this->render($context, $state->transitionTo(
                ExpenseHistoryView::AMOUNT_INPUT,
                $this->editingFilters($state),
                editingCurrency: $state->editingCurrency,
            ));
            return;
        }
        if ($state->view !== ExpenseHistoryView::FILTERS) {
            $this->render($context, $state->transitionTo(
                ExpenseHistoryView::FILTERS,
                $this->editingFilters($state),
                editingCurrency: $state->editingCurrency,
            ));
            return;
        }
        $this->restoreResults($context, $state);
    }

    private function restoreResults(TelegramFamilyMemberContext $context, ExpenseHistoryInteractionState $state): void
    {
        try {
            $this->pageRenderer->render($context, $state->currentCursor, $state->filters, $state->cardMessageId);
        } catch (\App\Core\Application\Pagination\StalePaginationCursorException) {
            $this->pageRenderer->render(
                $context,
                null,
                $state->filters,
                $state->cardMessageId,
                'expense.history.cursor_expired',
            );
        }
    }

    private function editingFilters(ExpenseHistoryInteractionState $state): ExpenseHistoryFilters
    {
        return $state->editingFilters ?? new ExpenseHistoryFilters();
    }

    private function render(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ?string $notice = null,
    ): void {
        $this->filterScreen->renderAndSave($context, $state, $notice);
    }

    private function answer(TelegramUpdate $update): void
    {
        if ($update->callbackQueryId === null) {
            return;
        }
        $this->telegramClient->answerCallbackQuery($update->callbackQueryId);
    }

    private function trans(string $key, TelegramFamilyMemberContext $context): string
    {
        return $this->translator->trans($key, [], null, $context->language);
    }
}
