<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Catalog\Application\Query\ListCategoriesQuery;
use App\Catalog\Application\Query\ListStoresQuery;
use App\Catalog\Application\Query\SearchCategoriesQuery;
use App\Catalog\Application\Query\SearchStoresQuery;
use App\Catalog\Domain\Entity\Category;
use App\Catalog\Domain\Entity\Store;
use App\Core\Application\Currency;
use App\Core\Application\CurrencyCatalog;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\Query\GetExpenseCurrenciesByLastPurchaseQuery;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Flow\Expense\ExpenseCurrencyOptions;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use Symfony\Contracts\Translation\TranslatorInterface;
use UnexpectedValueException;

final readonly class ExpenseEditSelectorScreen
{
    private const int PAGE_SIZE = 8;

    public function __construct(
        private MessageBusDispatcherInterface $messageBus,
        private CurrencyCatalog $currencies,
        private ExpenseEditCallbackData $callbackData,
        private ExpenseEditSessionValidator $sessionValidator,
        private MoneyAmountFormatter $amountFormatter,
        private TranslatorInterface $translator,
    ) {}

    public function render(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        InlineKeyboardBuilder $keyboard,
        ?string $error,
    ): string {
        return match ($session->view) {
            ExpenseEditView::STORE, ExpenseEditView::STORE_SEARCH => $this->renderStores($context, $session, $keyboard, $error),
            ExpenseEditView::CURRENCY,
            ExpenseEditView::CURRENCY_ALL,
            ExpenseEditView::CURRENCY_SEARCH,
            ExpenseEditView::CURRENCY_SEARCH_ALL => $this->renderCurrencies($context, $session, $keyboard, $error),
            ExpenseEditView::CATEGORIES, ExpenseEditView::CATEGORY, ExpenseEditView::CATEGORY_SEARCH => $this->renderCategories($context, $session, $keyboard, $error),
            default => throw new UnexpectedValueException('The current edit view does not use a selector screen.'),
        };
    }

    private function renderStores(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        InlineKeyboardBuilder $keyboard,
        ?string $error,
    ): string {
        $isSearchPrompt = $session->view === ExpenseEditView::STORE_SEARCH && $session->searchQuery === null;
        $stores = $isSearchPrompt ? [] : ($session->searchQuery === null
            ? $this->messageBus->dispatchQuery(new ListStoresQuery($context->activeFamily->getId(), $context->user->getId()))
            : $this->messageBus->dispatchQuery(new SearchStoresQuery(
                $context->activeFamily->getId(),
                $context->user->getId(),
                $session->searchQuery,
            )));
        /** @var list<Store> $stores */
        $page = $this->pageItems($stores, $session->page);
        foreach ($page['items'] as $store) {
            $keyboard->row()->button(
                $this->truncate((string) $store->getName()),
                $this->callbackData->forStore($session, $store->getId()),
            );
        }
        $this->addPageButtons($keyboard, $session, $page['page'], $page['pages'], 'sp');
        $keyboard->row()->button($this->trans($context, 'expense.history.edit.search'), $this->callbackData->forSession($session, 'ss'));
        $keyboard->row()->button($this->trans($context, 'expense.history.edit.back'), $this->callbackData->forSession($session, 'home'));
        $prompt = $isSearchPrompt
            ? 'expense.history.edit.store_search_prompt'
            : ($session->searchQuery === null
                ? 'expense.history.edit.store_prompt'
                : ($stores === [] ? 'expense.history.edit.no_results' : 'expense.history.edit.store_results'));

        return $this->screenText($context, $prompt, $error, $session->searchQuery === null ? [] : ['%{query}' => $this->escape($session->searchQuery)]);
    }

    private function renderCurrencies(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        InlineKeyboardBuilder $keyboard,
        ?string $error,
    ): string {
        $isSearch = in_array($session->view, [ExpenseEditView::CURRENCY_SEARCH, ExpenseEditView::CURRENCY_SEARCH_ALL], true);
        $isAllCurrencies = $session->view === ExpenseEditView::CURRENCY_ALL;
        $isSearchPrompt = $isSearch && $session->searchQuery === null;
        $currencies = match (true) {
            $isSearch => $session->searchQuery === null
                ? []
                : $this->currencies->search($session->searchQuery, $context->language),
            $isAllCurrencies => $this->currencies->all($context->language),
            default => $this->recentAndQuickCurrencies($context, $session),
        };
        /** @var list<Currency> $currencies */
        $page = $this->pageItems($currencies, $session->page);
        foreach ($page['items'] as $currency) {
            /** @var Currency $currency */
            $keyboard->row()->button(
                $currency->code . ' — ' . $this->truncate($currency->localizedName),
                $this->callbackData->forSession($session, 'u:' . strtolower($currency->code)),
            );
        }
        $this->addPageButtons($keyboard, $session, $page['page'], $page['pages'], 'up');
        if (!$isSearch) {
            $keyboard->row()->button(
                $this->trans(
                    $context,
                    $isAllCurrencies ? 'expense.history.edit.recent_currencies' : 'expense.history.edit.other_currencies',
                ),
                $this->callbackData->forSession($session, $isAllCurrencies ? 'ur' : 'ua'),
            );
        }
        $keyboard->row()->button($this->trans($context, 'expense.history.edit.search'), $this->callbackData->forSession($session, 'us'));
        $backAction = match ($session->view) {
            ExpenseEditView::CURRENCY_SEARCH => 'ur',
            ExpenseEditView::CURRENCY_SEARCH_ALL => 'ua',
            default => 'amount_menu',
        };
        $keyboard->row()->button(
            $this->trans($context, 'expense.history.edit.back'),
            $this->callbackData->forSession($session, $backAction),
        );
        $prompt = match (true) {
            $isSearchPrompt => 'expense.history.edit.currency_search_prompt',
            $isSearch && $currencies === [] => 'expense.history.edit.no_results',
            $isSearch => 'expense.history.edit.currency_results',
            $currencies === [] => 'expense.history.edit.no_recent_currencies',
            default => 'expense.history.edit.currency_prompt',
        };

        return $this->screenText(
            $context,
            $prompt,
            $error,
            $session->searchQuery === null ? [] : ['%{query}' => $this->escape($session->searchQuery)],
        );
    }

    private function renderCategories(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        InlineKeyboardBuilder $keyboard,
        ?string $error,
    ): string {
        if ($session->view === ExpenseEditView::CATEGORIES) {
            return $this->renderAllocationList($context, $session, $keyboard, $error);
        }
        $isSearchPrompt = $session->view === ExpenseEditView::CATEGORY_SEARCH && $session->searchQuery === null;
        $categories = $isSearchPrompt ? [] : ($session->searchQuery === null
            ? $this->messageBus->dispatchQuery(new ListCategoriesQuery($context->activeFamily->getId(), $context->user->getId()))
            : $this->messageBus->dispatchQuery(new SearchCategoriesQuery(
                $context->activeFamily->getId(),
                $context->user->getId(),
                $session->searchQuery,
            )));
        /** @var list<Category> $categories */
        $page = $this->pageItems($categories, $session->page);
        if ($session->allocationIndex !== null) {
            foreach ($page['items'] as $category) {
                $keyboard->row()->button(
                    $this->truncate((string) $category->getName()),
                    $this->callbackData->forCategory($session, $session->allocationIndex, $category->getId()),
                );
            }
        }
        $this->addPageButtons($keyboard, $session, $page['page'], $page['pages'], 'cp');
        $keyboard->row()->button($this->trans($context, 'expense.history.edit.search'), $this->callbackData->forSession($session, 'cs'));
        $keyboard->row()->button($this->trans($context, 'expense.history.edit.back'), $this->callbackData->forSession($session, 'allocations'));
        $prompt = $isSearchPrompt
            ? 'expense.history.edit.category_search_prompt'
            : ($session->searchQuery === null
                ? 'expense.history.edit.category_prompt'
                : ($categories === [] ? 'expense.history.edit.no_results' : 'expense.history.edit.category_results'));

        return $this->screenText($context, $prompt, $error, $session->searchQuery === null ? [] : ['%{query}' => $this->escape($session->searchQuery)]);
    }

    /**
     * @return list<Currency>
     */
    private function recentAndQuickCurrencies(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
    ): array {
        /** @var list<Currency> $recentCurrencies */
        $recentCurrencies = $this->messageBus->dispatchQuery(new GetExpenseCurrenciesByLastPurchaseQuery(
            $context->activeFamily->getId(),
            $context->user->getId(),
            $context->language,
        ));
        $codes = ExpenseCurrencyOptions::forDraft(
            $session->currency,
            array_map(static fn(Currency $currency): string => $currency->code, $recentCurrencies),
        );

        return $this->currencies->forCodes(
            array_map(static fn(string $code): CurrencyCode => CurrencyCode::fromString($code), $codes),
            $context->language,
        );
    }

    private function renderAllocationList(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        InlineKeyboardBuilder $keyboard,
        ?string $error,
    ): string {
        foreach ($session->allocations as $index => $allocation) {
            $name = $allocation->categoryName ?? $this->trans($context, 'expense.history.edit.category_missing');
            $amount = $allocation->amount === null
                ? $this->amount('0', $session->currency, $context->language)
                : $this->amount($allocation->amount, $session->currency, $context->language);
            $keyboard->row()->button($this->truncate($name), $this->callbackData->forSession($session, 'ar:' . $index));
            $keyboard->row()->button($amount, $this->callbackData->forSession($session, 'aa:' . $index))
                ->button($this->trans($context, 'expense.history.edit.remove'), $this->callbackData->forSession($session, 'ax:' . $index));
        }
        if ($this->sessionValidator->canAddAllocation($session)) {
            $keyboard->row()->button($this->trans($context, 'expense.history.edit.add_allocation'), $this->callbackData->forSession($session, 'add'));
        }
        $keyboard->row()->button($this->trans($context, 'expense.history.edit.done_categories'), $this->callbackData->forSession($session, 'home'));

        return $this->screenText($context, 'expense.history.edit.categories_prompt', $error);
    }

    /**
     * @param list<mixed> $items
     * @return array{items: list<mixed>, page: int, pages: int}
     */
    private function pageItems(array $items, int $page): array
    {
        $pages = max(1, (int) ceil(count($items) / self::PAGE_SIZE));
        $page = min(max($page, 0), $pages - 1);

        return ['items' => array_slice($items, $page * self::PAGE_SIZE, self::PAGE_SIZE), 'page' => $page, 'pages' => $pages];
    }

    private function addPageButtons(
        InlineKeyboardBuilder $keyboard,
        ExpenseEditSession $session,
        int $page,
        int $pages,
        string $prefix,
    ): void {
        if ($page > 0) {
            $keyboard->row()->button('‹', $this->callbackData->forSession($session, $prefix . ':' . ($page - 1)));
        }
        if ($page + 1 < $pages) {
            $keyboard->row()->button('›', $this->callbackData->forSession($session, $prefix . ':' . ($page + 1)));
        }
    }

    /** @param array<string, string> $parameters */
    private function screenText(
        TelegramFamilyMemberContext $context,
        string $key,
        ?string $error = null,
        array $parameters = [],
    ): string {
        $text = $this->trans($context, 'expense.history.edit.header', [
            '%{family_name}' => $this->escape((string) $context->activeFamily->getName()),
        ]) . "\n\n" . $this->trans($context, $key, $parameters);

        return $error === null ? $text : $text . "\n\n" . $this->escape($error);
    }

    /** @param array<string, string> $parameters */
    private function trans(
        TelegramFamilyMemberContext $context,
        string $key,
        array $parameters = [],
    ): string {
        return $this->translator->trans($key, $parameters, null, $context->language);
    }

    private function amount(string $amount, string $currency, string $locale): string
    {
        try {
            return $this->amountFormatter->format($amount, $currency, $locale);
        } catch (\Throwable) {
            return $amount . ' ' . $currency;
        }
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function truncate(string $value): string
    {
        return mb_strlen($value) > 40 ? mb_substr($value, 0, 37) . '…' : $value;
    }
}
