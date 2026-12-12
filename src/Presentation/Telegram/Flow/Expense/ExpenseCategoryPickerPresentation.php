<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Catalog\Domain\Entity\Category;
use App\Expense\Application\Draft\ExpenseDraft;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseCategoryPickerPresentation
{
    public function __construct(
        private ExpenseCategoryPickerKeyboard $keyboard,
        private ExpenseDraftScreen $draftScreen,
        private MoneyAmountFormatter $amountFormatter,
        private TranslatorInterface $translator,
    ) {}

    /**
     * @param list<Category> $categories
     */
    public function listPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        array $categories,
    ): string {
        if ($categories === []) {
            return $this->trans($context, 'expense.add.category.no_categories');
        }
        if ($this->keyboard->isSplitPicker($draftSession)) {
            return $this->trans($context, 'expense.add.split.pick_category');
        }
        $default = $this->keyboard->defaultCategory($draftSession, $categories);
        if ($default === null) {
            return $this->amountPrompt($context, $draftSession->draft, 'expense.add.category.prompt');
        }

        return $this->trans($context, 'expense.add.category.prompt_default', [
            '%{amount}' => $this->amount($context, $draftSession->draft),
            '%{currency}' => $this->currency($context, $draftSession->draft),
            '%{store_name}' => $this->escape((string) $this->draftScreen->expenseStoreName($context, $draftSession)),
            '%{category_name}' => $this->escape((string) $default->getName()),
        ]);
    }

    public function searchPrompt(TelegramFamilyMemberContext $context): string
    {
        return $this->trans($context, 'expense.add.category.search.prompt');
    }

    /**
     * @param list<Category> $categories
     */
    public function searchResultPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        array $categories,
    ): string {
        $key = $categories === [] ? 'expense.add.category.search.none' : 'expense.add.category.search.results';

        return $this->trans($context, $key, [
            '%{query}' => $this->escape($draftSession->interaction->categoryFlow->searchQuery ?? ''),
        ]);
    }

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
        return $this->keyboard->listButtons($context, $draftSession, $categories, $page);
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
        return $this->keyboard->searchButtons($context, $draftSession, $categories, $page);
    }

    /**
     * @return list<array{text: string, callback: string, row?: int}>
     */
    public function searchPromptButtons(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
    ): array {
        return $this->keyboard->searchPromptButtons($context, $draftSession);
    }

    private function amountPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        string $key,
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
        return $draft->currency ?? $context->activeFamily->defaultExpenseCurrency;
    }


    /**
     * @param array<string, string> $parameters
     */
    private function trans(
        TelegramFamilyMemberContext $context,
        string $key,
        array $parameters = [],
    ): string {
        return $this->translator->trans($key, $parameters, null, $context->language);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

}
