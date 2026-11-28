<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Catalog\Domain\Entity\Category;
use App\Expense\Domain\ExpenseDraft;
use App\Expense\Domain\ExpenseDraftStep;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseCategoryPickerPresentation
{
    public function __construct(
        private ExpenseDraftCallbackData $callbackData,
        private ExpenseDraftScreen $draftScreen,
        private MoneyAmountFormatter $amountFormatter,
        private TranslatorInterface $translator,
    ) {
    }

    /** @param list<Category> $categories */
    public function listPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        array $categories
    ): string {
        if ($categories === []) {
            return $this->trans($context, 'expense.add.category.no_categories');
        }
        if ($this->isSplitPicker($draft)) {
            return $this->trans($context, 'expense.add.split.pick_category');
        }
        $default = $this->defaultCategory($draft, $categories);
        if ($default === null) {
            return $this->amountPrompt($context, $draft, 'expense.add.category.prompt');
        }

        return $this->trans($context, 'expense.add.category.prompt_default', [
            '%{amount}' => $this->amount($context, $draft),
            '%{currency}' => $this->currency($context, $draft),
            '%{store_name}' => $this->escape((string) $this->draftScreen->expenseStoreName($context, $draft)),
            '%{category_name}' => $this->escape((string) $default->getName()),
        ]);
    }

    public function searchPrompt(TelegramFamilyMemberContext $context): string
    {
        return $this->trans($context, 'expense.add.category.search.prompt');
    }

    /** @param list<Category> $categories */
    public function searchResultPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        array $categories
    ): string {
        $key = $categories === [] ? 'expense.add.category.search.none' : 'expense.add.category.search.results';

        return $this->trans($context, $key, [
            '%{query}' => $this->escape($draft->categoryFlow->searchQuery ?? ''),
        ]);
    }

    /**
     * @param list<Category> $categories
     * @return list<array{text: string, callback: string, row?: int}>
     */
    public function listButtons(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        array $categories,
        int $page
    ): array {
        $buttons = $this->categoryButtons($context, $draft, array_slice($categories, $page * 8, 8));
        $buttons = array_merge($buttons, $this->listControlButtons($context, $draft, $categories));

        return array_merge($buttons, $this->pageButtons($context, $draft, $page, count($categories)));
    }

    /**
     * @param list<Category> $categories
     * @return list<array{text: string, callback: string}>
     */
    private function listControlButtons(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        array $categories
    ): array {
        $splitPicker = $this->isSplitPicker($draft);
        $buttons = $categories === []
            ? [$this->button($context, $draft, 'expense.add.category.create_first', CallbackActions::EXPENSE_CATEGORY_CREATE_ACTION)]
            : [$this->button($context, $draft, $splitPicker ? 'expense.add.split.search' : 'expense.add.category.search.button', $this->searchAction($draft))];
        if ($categories !== [] && !$splitPicker) {
            if ($this->defaultCategory($draft, $categories) !== null) {
                $buttons[] = $this->button($context, $draft, 'expense.add.category.continue', CallbackActions::EXPENSE_CATEGORY_CONTINUE_ACTION);
            }
            $buttons[] = $this->button($context, $draft, 'expense.add.category.split', CallbackActions::EXPENSE_CATEGORY_SPLIT_ACTION);
        }
        $backKey = $splitPicker ? 'expense.add.split.back' : ($draft->returnStep === 'review' ? 'expense.add.btn.back_to_review' : 'common.back');
        $backAction = $splitPicker ? CallbackActions::EXPENSE_SPLIT_PICK_BACK_ACTION : CallbackActions::EXPENSE_CATEGORY_BACK_ACTION;
        $buttons[] = $this->button($context, $draft, $backKey, $backAction);

        return $buttons;
    }

    /**
     * @param list<Category> $categories
     * @return list<array{text: string, callback: string, row?: int}>
     */
    public function searchButtons(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        array $categories,
        int $page
    ): array {
        $buttons = $this->categoryButtons($context, $draft, array_slice($categories, $page * 8, 8));
        $buttons[] = $this->button(
            $context,
            $draft,
            'expense.add.category.search.create',
            CallbackActions::EXPENSE_CATEGORY_CREATE_QUERY_ACTION,
            ['%{query}' => $draft->categoryFlow->searchQuery ?? '']
        );
        $buttons[] = $this->button(
            $context,
            $draft,
            'expense.add.category.search.back',
            $this->searchBackAction($draft)
        );

        return array_merge($buttons, $this->pageButtons($context, $draft, $page, count($categories)));
    }

    /** @return list<array{text: string, callback: string}> */
    public function searchPromptButtons(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft
    ): array {
        return [$this->button($context, $draft, 'expense.add.category.search.back', $this->searchBackAction($draft))];
    }

    /**
     * @param list<Category> $categories
     * @return list<array{text: string, callback: string, row?: int}>
     */
    private function categoryButtons(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        array $categories
    ): array {
        $buttons = [];
        foreach ($categories as $index => $category) {
            if ($this->isSplitPicker($draft) && $this->isAllocated($draft, $category)) {
                continue;
            }
            $default = $draft->defaultCategoryId?->equals($category->getId()) ?? false;
            $buttons[] = [
                'text' => ($default ? '⭐ ✓ ' : '') . $this->truncateButton((string) $category->getName()),
                'callback' => $this->callbackData->forCategory($draft, $category->getId()),
                'row' => intdiv($index, 2),
            ];
        }

        return $buttons;
    }

    /** @return list<array{text: string, callback: string}> */
    private function pageButtons(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        int $page,
        int $count
    ): array {
        $lastPage = max(0, (int) ceil($count / 8) - 1);
        $buttons = [];
        if ($page > 0) {
            $buttons[] = $this->button(
                $context,
                $draft,
                'expense.add.pagination.previous',
                CallbackActions::EXPENSE_CATEGORY_PAGE_ACTION_PREFIX . ($page - 1)
            );
        }
        if ($page < $lastPage) {
            $buttons[] = $this->button(
                $context,
                $draft,
                'expense.add.pagination.next',
                CallbackActions::EXPENSE_CATEGORY_PAGE_ACTION_PREFIX . ($page + 1)
            );
        }

        return $buttons;
    }

    /** @param list<Category> $categories */
    private function defaultCategory(ExpenseDraft $draft, array $categories): ?Category
    {
        foreach ($categories as $category) {
            if ($draft->defaultCategoryId?->equals($category->getId())) {
                return $category;
            }
        }

        return null;
    }

    private function isAllocated(ExpenseDraft $draft, Category $category): bool
    {
        foreach ($draft->categoryAllocations as $allocation) {
            if ($allocation->categoryId->equals($category->getId())) {
                return true;
            }
        }

        return false;
    }

    private function amountPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        string $key
    ): string {
        return $this->trans($context, $key, [
            '%{amount}' => $this->amount($context, $draft),
            '%{currency}' => $this->currency($context, $draft),
        ]);
    }

    private function amount(TelegramFamilyMemberContext $context, ExpenseDraft $draft): string
    {
        return $draft->amount === null
            ? ''
            : $this->amountFormatter->formatNumber($draft->amount, $this->currency($context, $draft), $context->language);
    }

    private function currency(TelegramFamilyMemberContext $context, ExpenseDraft $draft): string
    {
        return $draft->currency ?? (string) $context->activeFamily->getDefaultExpenseCurrency();
    }

    private function isSplitPicker(ExpenseDraft $draft): bool
    {
        return in_array($draft->currentStep, [ExpenseDraftStep::SPLIT_PICK_CATEGORY, ExpenseDraftStep::SPLIT_SEARCH], true);
    }

    private function searchAction(ExpenseDraft $draft): string
    {
        return $this->isSplitPicker($draft)
            ? CallbackActions::EXPENSE_SPLIT_SEARCH_ACTION
            : CallbackActions::EXPENSE_CATEGORY_SEARCH_ACTION;
    }

    private function searchBackAction(ExpenseDraft $draft): string
    {
        return $this->isSplitPicker($draft)
            ? CallbackActions::EXPENSE_SPLIT_SEARCH_BACK_ACTION
            : CallbackActions::EXPENSE_CATEGORY_SEARCH_BACK_ACTION;
    }

    /**
     * @param array<string, string> $parameters
     * @return array{text: string, callback: string}
     */
    private function button(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        string $key,
        string $action,
        array $parameters = []
    ): array {
        return [
            'text' => $this->truncateButton($this->trans($context, $key, $parameters)),
            'callback' => $this->callbackData->forDraft($draft, $action),
        ];
    }

    /** @param array<string, string> $parameters */
    private function trans(
        TelegramFamilyMemberContext $context,
        string $key,
        array $parameters = []
    ): string {
        return $this->translator->trans($key, $parameters, null, $context->language);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function truncateButton(string $value): string
    {
        return mb_strlen($value) > 40 ? mb_substr($value, 0, 37) . '…' : $value;
    }
}
