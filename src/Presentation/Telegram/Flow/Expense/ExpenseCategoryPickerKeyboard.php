<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Catalog\Domain\Entity\Category;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseCategoryPickerKeyboard
{
    public function __construct(
        private ExpenseDraftCallbackData $callbackData,
        private TranslatorInterface $translator,
    ) {}

    /**
     * @param list<Category> $categories
     * @return list<array{text: string, callback: string, row?: int}>
     */
    public function listButtons(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        array $categories,
        int $page,
    ): array {
        $buttons = $this->categoryButtons($draftSession, array_slice($categories, $page * 8, 8));
        $row = (int) ceil(count($buttons) / 2);
        $controls = $this->listControlButtons($context, $draftSession, $categories, $row);

        return array_merge(
            $buttons,
            $controls,
            $this->pageButtons($context, $draftSession, $page, count($categories), $row + count($controls)),
        );
    }

    /**
     * @param list<Category> $categories
     * @return list<array{text: string, callback: string, row?: int}>
     */
    public function searchButtons(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        array $categories,
        int $page,
    ): array {
        $buttons = $this->categoryButtons($draftSession, array_slice($categories, $page * 8, 8));
        $row = (int) ceil(count($buttons) / 2);
        $buttons[] = $this->button(
            $context,
            $draftSession,
            'expense.add.category.search.create',
            CallbackActions::EXPENSE_CATEGORY_CREATE_QUERY_ACTION,
            ['%{query}' => $draftSession->interaction->categoryFlow->searchQuery ?? ''],
            $row++,
        );
        $buttons[] = $this->button(
            $context,
            $draftSession,
            'expense.add.category.search.back',
            $this->searchBackAction($draftSession),
            row: $row++,
        );

        return array_merge($buttons, $this->pageButtons($context, $draftSession, $page, count($categories), $row));
    }

    /**
     * @return list<array{text: string, callback: string, row?: int}>
     */
    public function searchPromptButtons(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
    ): array {
        return [$this->button($context, $draftSession, 'expense.add.category.search.back', $this->searchBackAction($draftSession))];
    }

    /**
     * @param list<Category> $categories
     */
    public function defaultCategory(ExpenseDraftSession $draftSession, array $categories): ?Category
    {
        foreach ($categories as $category) {
            if ($draftSession->draft->defaultCategoryId?->equals($category->getId())) {
                return $category;
            }
        }

        return null;
    }

    public function isSplitPicker(ExpenseDraftSession $draftSession): bool
    {
        return in_array($draftSession->interaction->currentStep, [
            ExpenseDraftStep::SPLIT_PICK_CATEGORY,
            ExpenseDraftStep::SPLIT_SEARCH,
        ], true);
    }

    /**
     * @param list<Category> $categories
     * @return list<array{text: string, callback: string, row?: int}>
     */
    private function listControlButtons(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        array $categories,
        int $firstRow,
    ): array {
        $splitPicker = $this->isSplitPicker($draftSession);
        $buttons = [$this->primaryListButton($context, $draftSession, $categories, $firstRow)];
        if ($categories !== [] && !$splitPicker) {
            $buttons = array_merge(
                $buttons,
                $this->categoryActionButtons($context, $draftSession, $categories, $firstRow + 1),
            );
        }
        $backKey = $splitPicker ? 'expense.add.split.back' : ($draftSession->interaction->returnStep === 'review' ? 'expense.add.btn.back_to_review' : 'common.back');
        $backAction = $splitPicker ? CallbackActions::EXPENSE_SPLIT_PICK_BACK_ACTION : CallbackActions::EXPENSE_CATEGORY_BACK_ACTION;
        $buttons[] = $this->button($context, $draftSession, $backKey, $backAction, row: $firstRow + count($buttons));

        return $buttons;
    }

    /**
     * @param list<Category> $categories
     * @return array{text: string, callback: string, row?: int}
     */
    private function primaryListButton(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        array $categories,
        int $row,
    ): array {
        if ($categories === []) {
            return $this->button(
                $context,
                $draftSession,
                'expense.add.category.create_first',
                CallbackActions::EXPENSE_CATEGORY_CREATE_ACTION,
                row: $row,
            );
        }

        $key = $this->isSplitPicker($draftSession)
            ? 'expense.add.split.search'
            : 'expense.add.category.search.button';

        return $this->button($context, $draftSession, $key, $this->searchAction($draftSession), row: $row);
    }

    /**
     * @param list<Category> $categories
     * @return list<array{text: string, callback: string, row?: int}>
     */
    private function categoryActionButtons(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        array $categories,
        int $row,
    ): array {
        $buttons = [];
        if ($this->defaultCategory($draftSession, $categories) !== null) {
            $buttons[] = $this->button(
                $context,
                $draftSession,
                'expense.add.category.continue',
                CallbackActions::EXPENSE_CATEGORY_CONTINUE_ACTION,
                row: $row++,
            );
        }
        $buttons[] = $this->button(
            $context,
            $draftSession,
            'expense.add.category.split',
            CallbackActions::EXPENSE_CATEGORY_SPLIT_ACTION,
            row: $row,
        );

        return $buttons;
    }

    /**
     * @param list<Category> $categories
     * @return list<array{text: string, callback: string, row?: int}>
     */
    private function categoryButtons(ExpenseDraftSession $draftSession, array $categories): array
    {
        $buttons = [];
        foreach ($categories as $category) {
            if ($this->isSplitPicker($draftSession) && $this->isAllocated($draftSession, $category)) {
                continue;
            }
            $default = $draftSession->draft->defaultCategoryId?->equals($category->getId()) ?? false;
            $buttons[] = [
                'text' => ($default ? '⭐ ✓ ' : '') . $this->truncateButton((string) $category->getName()),
                'callback' => $this->callbackData->forCategory($draftSession, $category->getId()),
                'row' => intdiv(count($buttons), 2),
            ];
        }

        return $buttons;
    }

    /**
     * @return list<array{text: string, callback: string, row?: int}>
     */
    private function pageButtons(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        int $page,
        int $count,
        int $row,
    ): array {
        $lastPage = max(0, (int) ceil($count / 8) - 1);
        $buttons = [];
        if ($page > 0) {
            $buttons[] = $this->button(
                $context,
                $draftSession,
                'expense.add.pagination.previous',
                CallbackActions::EXPENSE_CATEGORY_PAGE_ACTION_PREFIX . ($page - 1),
                row: $row,
            );
        }
        if ($page < $lastPage) {
            $buttons[] = $this->button(
                $context,
                $draftSession,
                'expense.add.pagination.next',
                CallbackActions::EXPENSE_CATEGORY_PAGE_ACTION_PREFIX . ($page + 1),
                row: $row,
            );
        }

        return $buttons;
    }

    private function isAllocated(ExpenseDraftSession $draftSession, Category $category): bool
    {
        foreach ($draftSession->draft->categoryAllocations as $allocation) {
            if ($allocation->categoryId->equals($category->getId())) {
                return true;
            }
        }

        return false;
    }

    private function searchAction(ExpenseDraftSession $draftSession): string
    {
        return $this->isSplitPicker($draftSession)
            ? CallbackActions::EXPENSE_SPLIT_SEARCH_ACTION
            : CallbackActions::EXPENSE_CATEGORY_SEARCH_ACTION;
    }

    private function searchBackAction(ExpenseDraftSession $draftSession): string
    {
        return $this->isSplitPicker($draftSession)
            ? CallbackActions::EXPENSE_SPLIT_SEARCH_BACK_ACTION
            : CallbackActions::EXPENSE_CATEGORY_SEARCH_BACK_ACTION;
    }

    /**
     * @param array<string, string> $parameters
     * @return array{text: string, callback: string, row?: int}
     */
    private function button(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $key,
        string $action,
        array $parameters = [],
        ?int $row = null,
    ): array {
        $button = [
            'text' => $this->truncateButton($this->translator->trans($key, $parameters, null, $context->language)),
            'callback' => $this->callbackData->forDraftSession($draftSession, $action),
        ];
        if ($row !== null) {
            $button['row'] = $row;
        }

        return $button;
    }

    private function truncateButton(string $value): string
    {
        return mb_strlen($value) > 40 ? mb_substr($value, 0, 37) . '…' : $value;
    }
}
