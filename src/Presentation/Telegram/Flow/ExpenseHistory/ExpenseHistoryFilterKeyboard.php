<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Catalog\Application\Query\ListCategoriesQuery;
use App\Catalog\Application\Query\ListStoresQuery;
use App\Catalog\Domain\Entity\Category;
use App\Catalog\Domain\Entity\Store;
use App\Core\Application\Currency;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\Query\ExpenseHistoryFilters;
use App\Expense\Application\Query\GetExpenseCurrenciesByLastPurchaseQuery;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use Symfony\Contracts\Translation\TranslatorInterface;
use UnexpectedValueException;

final readonly class ExpenseHistoryFilterKeyboard
{
    private const int PAGE_SIZE = 8;
    private const int CURRENCY_PAGE_SIZE = 9;

    public function __construct(
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private TranslatorInterface $translator,
    ) {}

    public function build(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
    ): ExpenseHistoryFilterKeyboardResult {
        return match ($state->view) {
            ExpenseHistoryView::FILTERS => $this->buildForm($context, $state),
            ExpenseHistoryView::STORE_SELECTOR => $this->buildStoreSelector($context, $state),
            ExpenseHistoryView::CATEGORY_SELECTOR => $this->buildCategorySelector($context, $state),
            ExpenseHistoryView::CURRENCY_SELECTOR => $this->buildCurrencySelector($context, $state),
            ExpenseHistoryView::DATE_INPUT => $this->buildDateInput($context),
            ExpenseHistoryView::AMOUNT_INPUT => $this->buildAmountInput($context),
            ExpenseHistoryView::PAGE => throw new UnexpectedValueException('History filter screen requires a filter view.'),
            ExpenseHistoryView::DELETE_CONFIRMATION => throw new UnexpectedValueException('Delete confirmation is not a filter view.'),
        };
    }

    private function buildForm(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
    ): ExpenseHistoryFilterKeyboardResult {
        $filters = $this->editingFilters($state);
        $keyboard = new InlineKeyboardBuilder();
        $keyboard->row()->button($this->trans('expense.history.filters.store', $context), CallbackActions::EXPENSE_HISTORY_FILTER_STORE);
        $keyboard->button($this->trans('expense.history.filters.category', $context), CallbackActions::EXPENSE_HISTORY_FILTER_CATEGORY);
        $keyboard->row()->button($this->trans('expense.history.filters.date', $context), CallbackActions::EXPENSE_HISTORY_FILTER_DATE);
        $keyboard->button($this->trans('expense.history.filters.amount', $context), CallbackActions::EXPENSE_HISTORY_FILTER_AMOUNT);
        if ($filters->hasAmountRange()) {
            $keyboard->row()->button($this->trans('expense.history.filters.currency', $context), CallbackActions::EXPENSE_HISTORY_FILTER_CURRENCY);
        }
        $keyboard->row()->button($this->trans('expense.history.filters.apply', $context), CallbackActions::EXPENSE_HISTORY_APPLY_FILTERS);
        $keyboard->row()->button($this->trans('expense.history.filters.clear_all', $context), CallbackActions::EXPENSE_HISTORY_FILTER_CLEAR_ALL);
        $keyboard->button($this->trans('expense.history.filters.back', $context), CallbackActions::EXPENSE_HISTORY_FILTER_BACK);

        return new ExpenseHistoryFilterKeyboardResult($keyboard->toArray());
    }

    private function buildStoreSelector(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
    ): ExpenseHistoryFilterKeyboardResult {
        /** @var list<Store> $stores */
        $stores = $this->messageBusDispatcher->dispatchQuery(new ListStoresQuery(
            $context->activeFamily->familyId,
            $context->user->getId(),
        ));
        usort($stores, static fn(Store $left, Store $right): int => strcasecmp(
            (string) $left->getName(),
            (string) $right->getName(),
        ));
        $keyboard = new InlineKeyboardBuilder();
        $keyboard->row()->button($this->trans('expense.history.filters.any_store', $context), CallbackActions::EXPENSE_HISTORY_FILTER_CLEAR_STORE);
        $page = $this->page($state->selectorPage, count($stores), self::PAGE_SIZE);
        $items = array_slice($stores, $page * self::PAGE_SIZE, self::PAGE_SIZE);
        $ids = [];
        foreach ($items as $index => $store) {
            $id = $store->getId()->toRfc4122();
            $ids[] = $id;
            $label = $this->isStoreSelected($state, $id) ? '✓ ' . (string) $store->getName() : (string) $store->getName();
            $keyboard->button($this->truncate($label), CallbackActions::EXPENSE_HISTORY_FILTER_STORE_PREFIX . $id);
            if ($index % 2 === 1) {
                $keyboard->row();
            }
        }
        $keyboard->row();
        $this->appendPageButtons($keyboard, $context, 'store', $page, count($stores), self::PAGE_SIZE);
        $keyboard->row()->button($this->trans('expense.history.filters.selector_done', $context), CallbackActions::EXPENSE_HISTORY_FILTER_BACK);

        return new ExpenseHistoryFilterKeyboardResult($keyboard->toArray(), $ids, $page);
    }

    private function buildCategorySelector(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
    ): ExpenseHistoryFilterKeyboardResult {
        /** @var list<Category> $categories */
        $categories = $this->messageBusDispatcher->dispatchQuery(new ListCategoriesQuery(
            $context->activeFamily->familyId,
            $context->user->getId(),
        ));
        usort($categories, static fn(Category $left, Category $right): int => strcasecmp(
            (string) $left->getName(),
            (string) $right->getName(),
        ));
        $keyboard = new InlineKeyboardBuilder();
        $keyboard->row()->button($this->trans('expense.history.filters.any_category', $context), CallbackActions::EXPENSE_HISTORY_FILTER_CLEAR_CATEGORY);
        $page = $this->page($state->selectorPage, count($categories), self::PAGE_SIZE);
        $items = array_slice($categories, $page * self::PAGE_SIZE, self::PAGE_SIZE);
        $ids = [];
        foreach ($items as $index => $category) {
            $id = $category->getId()->toRfc4122();
            $ids[] = $id;
            $label = $this->isCategorySelected($state, $id) ? '✓ ' . (string) $category->getName() : (string) $category->getName();
            $keyboard->button($this->truncate($label), CallbackActions::EXPENSE_HISTORY_FILTER_CATEGORY_PREFIX . $id);
            if ($index % 2 === 1) {
                $keyboard->row();
            }
        }
        $keyboard->row();
        $this->appendPageButtons($keyboard, $context, 'category', $page, count($categories), self::PAGE_SIZE);
        $keyboard->row()->button($this->trans('expense.history.filters.selector_done', $context), CallbackActions::EXPENSE_HISTORY_FILTER_BACK);

        return new ExpenseHistoryFilterKeyboardResult($keyboard->toArray(), $ids, $page);
    }

    private function buildCurrencySelector(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
    ): ExpenseHistoryFilterKeyboardResult {
        /** @var list<Currency> $currencies */
        $currencies = $this->messageBusDispatcher->dispatchQuery(new GetExpenseCurrenciesByLastPurchaseQuery(
            $context->activeFamily->familyId,
            $context->user->getId(),
            $context->language,
        ));
        $page = $this->page($state->selectorPage, count($currencies), self::CURRENCY_PAGE_SIZE);
        $items = array_slice($currencies, $page * self::CURRENCY_PAGE_SIZE, self::CURRENCY_PAGE_SIZE);
        $keyboard = new InlineKeyboardBuilder();
        foreach ($items as $index => $currency) {
            $id = $currency->code;
            $label = $currency->code . ' — ' . $currency->localizedName;
            if ($id === $state->editingCurrency) {
                $label = '✓ ' . $label;
            }
            $keyboard->button($label, CallbackActions::EXPENSE_HISTORY_FILTER_CURRENCY_PREFIX . $id);
            if ($index % 3 === 2) {
                $keyboard->row();
            }
        }
        $keyboard->row();
        $this->appendPageButtons($keyboard, $context, 'currency', $page, count($currencies), self::CURRENCY_PAGE_SIZE);
        $keyboard->row()->button($this->trans('expense.history.filters.back', $context), CallbackActions::EXPENSE_HISTORY_FILTER_BACK);

        return new ExpenseHistoryFilterKeyboardResult(
            $keyboard->toArray(),
            array_map(static fn(Currency $currency): string => $currency->code, $items),
            $page,
        );
    }

    private function buildDateInput(TelegramFamilyMemberContext $context): ExpenseHistoryFilterKeyboardResult
    {
        $keyboard = new InlineKeyboardBuilder();
        $keyboard->row()->button($this->trans('expense.history.filters.clear_date', $context), CallbackActions::EXPENSE_HISTORY_FILTER_CLEAR_DATE);
        $keyboard->button($this->trans('expense.history.filters.back', $context), CallbackActions::EXPENSE_HISTORY_FILTER_BACK);

        return new ExpenseHistoryFilterKeyboardResult($keyboard->toArray());
    }

    private function buildAmountInput(TelegramFamilyMemberContext $context): ExpenseHistoryFilterKeyboardResult
    {
        $keyboard = new InlineKeyboardBuilder();
        $keyboard->row()->button($this->trans('expense.history.filters.currency', $context), CallbackActions::EXPENSE_HISTORY_FILTER_CURRENCY);
        $keyboard->row()->button($this->trans('expense.history.filters.clear_amount', $context), CallbackActions::EXPENSE_HISTORY_FILTER_CLEAR_AMOUNT);
        $keyboard->button($this->trans('expense.history.filters.back', $context), CallbackActions::EXPENSE_HISTORY_FILTER_BACK);

        return new ExpenseHistoryFilterKeyboardResult($keyboard->toArray());
    }

    private function appendPageButtons(
        InlineKeyboardBuilder $keyboard,
        TelegramFamilyMemberContext $context,
        string $selector,
        int $page,
        int $count,
        int $pageSize,
    ): void {
        $lastPage = max(0, (int) ceil($count / $pageSize) - 1);
        if ($page > 0) {
            $keyboard->button(
                $this->trans('expense.history.previous', $context),
                CallbackActions::EXPENSE_HISTORY_FILTER_PAGE_PREFIX . $selector . ':' . ($page - 1),
            );
        }
        if ($page < $lastPage) {
            $keyboard->button(
                $this->trans('expense.history.next', $context),
                CallbackActions::EXPENSE_HISTORY_FILTER_PAGE_PREFIX . $selector . ':' . ($page + 1),
            );
        }
    }

    private function page(int $requested, int $count, int $pageSize): int
    {
        return min(max(0, $requested), max(0, (int) ceil($count / $pageSize) - 1));
    }

    private function editingFilters(ExpenseHistoryInteractionState $state): ExpenseHistoryFilters
    {
        return $state->editingFilters ?? throw new UnexpectedValueException('Expense history filter state is missing.');
    }

    private function isStoreSelected(ExpenseHistoryInteractionState $state, string $id): bool
    {
        foreach ($this->editingFilters($state)->storeIds as $storeId) {
            if ($storeId->toRfc4122() === $id) {
                return true;
            }
        }

        return false;
    }

    private function isCategorySelected(ExpenseHistoryInteractionState $state, string $id): bool
    {
        foreach ($this->editingFilters($state)->categoryIds as $categoryId) {
            if ($categoryId->toRfc4122() === $id) {
                return true;
            }
        }

        return false;
    }

    private function truncate(string $label): string
    {
        return mb_strlen($label) > 60 ? mb_substr($label, 0, 57) . '…' : $label;
    }

    private function trans(string $key, TelegramFamilyMemberContext $context): string
    {
        return $this->translator->trans($key, [], null, $context->language);
    }
}
