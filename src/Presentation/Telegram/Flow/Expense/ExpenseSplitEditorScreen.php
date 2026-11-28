<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Expense\Domain\ExpenseAllocationTotals;
use App\Expense\Domain\ExpenseDraft;
use App\Expense\Domain\ExpenseDraftStep;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseSplitEditorScreen
{
    public function __construct(
        private ExpenseCategoryPickerScreen $pickerScreen,
        private ExpenseDraftScreen $draftScreen,
        private ExpenseDraftCallbackData $callbackData,
        private ExpenseSplitCalculator $calculator,
        private MoneyAmountFormatter $amountFormatter,
        private TranslatorInterface $translator,
        #[Autowire('%app.expense.allocations.max_rows%')]
        private int $maxRows = 20,
    ) {
    }

    public function render(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ?int $messageId,
        ?string $errorKey = null,
        ?string $errorText = null,
        ?string $notice = null
    ): int {
        if (in_array($draft->currentStep, [ExpenseDraftStep::SPLIT_PICK_CATEGORY, ExpenseDraftStep::SPLIT_SEARCH], true)) {
            return $this->pickerScreen->render($context, $draft, $messageId, $errorKey);
        }
        if ($draft->currentStep === ExpenseDraftStep::SPLIT_AMOUNT) {
            return $this->renderAmountPrompt($context, $draft, $messageId, $errorKey, $errorText);
        }

        return $this->renderEditor($context, $draft, $messageId, $errorKey, $errorText, $notice);
    }

    public function renderEditor(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ?int $messageId,
        ?string $errorKey = null,
        ?string $errorText = null,
        ?string $notice = null
    ): int {
        $totals = $this->calculator->totals($context, $draft);
        return $this->draftScreen->renderFlowStep(
            $context,
            $draft,
            $messageId,
            $this->editorPrompt($context, $draft, $totals, $notice),
            $this->editorButtons($context, $draft, $totals),
            $errorKey,
            $errorText
        );
    }

    public function renderCategoryPicker(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ?int $messageId,
        ?string $errorKey = null
    ): int {
        return $this->pickerScreen->render($context, $draft, $messageId, $errorKey);
    }

    private function renderAmountPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ?int $messageId,
        ?string $errorKey,
        ?string $errorText
    ): int {
        return $this->draftScreen->renderFlowStep(
            $context,
            $draft,
            $messageId,
            $this->amountPromptText($context, $draft),
            $this->amountPromptButtons($context, $draft),
            $errorKey,
            $errorText
        );
    }

    /**
     */
    private function editorPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ExpenseAllocationTotals $totals,
        ?string $notice
    ): string {
        $notices = array_filter([
            $notice,
            count($draft->categoryAllocations) >= $this->maxRows
                ? $this->trans($context, 'expense.add.split.error.limit')
                : null,
        ]);
        $prompt = $this->summaryPrompt($context, $draft, $totals);

        return $notices === [] ? $prompt : implode("\n\n", $notices) . "\n\n" . $prompt;
    }

    /**
     * @return list<array{text: string, callback: string, row?: int}>
     */
    private function editorButtons(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ExpenseAllocationTotals $totals
    ): array {
        $buttons = $this->rowButtons($context, $draft);
        if (count($draft->categoryAllocations) < $this->maxRows) {
            $buttons[] = $this->button($context, $draft, 'expense.add.split.add', CallbackActions::EXPENSE_SPLIT_ADD_ACTION);
        }
        if ($this->hasRemaining($totals, $draft)) {
            $buttons[] = $this->button(
                $context,
                $draft,
                'expense.add.split.add_remaining',
                CallbackActions::EXPENSE_SPLIT_ADD_REMAINING_ACTION,
                $this->format($context, $totals->remaining, $draft)
            );
        }
        $buttons[] = $this->button($context, $draft, 'expense.add.split.done', CallbackActions::EXPENSE_SPLIT_DONE_ACTION);
        $buttons[] = $this->button($context, $draft, 'expense.add.split.back', CallbackActions::EXPENSE_SPLIT_BACK_ACTION);

        return $buttons;
    }

    private function amountPromptText(TelegramFamilyMemberContext $context, ExpenseDraft $draft): string
    {
        $targetRow = $draft->categoryFlow->targetRow;
        $excludedRow = $draft->returnStep === 'split_edit' ? $targetRow : null;
        $totals = $this->calculator->totals($context, $draft, $excludedRow);
        $categoryNames = $this->draftScreen->categoryNames($context);
        $categoryId = $draft->categoryFlow->targetCategoryId?->toRfc4122() ?? '';
        $category = $categoryNames[$categoryId] ?? $this->trans($context, 'expense.add.category.unavailable_generic');

        return $this->trans($context, 'expense.add.split.enter_amount', [
            '%{category_name}' => $this->escape($category),
            '%{remaining}' => $this->format($context, $totals->remaining, $draft),
            '%{currency}' => $this->currency($context, $draft),
        ]);
    }

    /**
     * @return list<array{text: string, callback: string}>
     */
    private function amountPromptButtons(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft
    ): array {
        $totals = $this->calculator->totals($context, $draft);
        $buttons = [];
        if ($draft->categoryFlow->targetRow === count($draft->categoryAllocations)
            && $this->hasRemaining($totals, $draft)) {
            $buttons[] = $this->button(
                $context,
                $draft,
                'expense.add.split.use_remaining',
                CallbackActions::EXPENSE_SPLIT_USE_REMAINING_ACTION,
                $this->format($context, $totals->remaining, $draft)
            );
        }
        $buttons[] = $this->button($context, $draft, 'expense.add.split.back', CallbackActions::EXPENSE_SPLIT_AMOUNT_BACK_ACTION);

        return $buttons;
    }

    /**
     */
    private function summaryPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ExpenseAllocationTotals $totals
    ): string {
        $key = bccomp($totals->excess, '0', $totals->precision) > 0
            ? 'expense.add.split.summary_over'
            : 'expense.add.split.summary';
        $value = $totals->excess;

        return $this->trans($context, 'expense.add.split.title') . "\n"
            . $this->trans($context, $key, [
            '%{amount}' => $this->format($context, $totals->total, $draft),
            '%{allocated}' => $this->format($context, $totals->allocated, $draft),
            '%{remaining}' => $this->format($context, $totals->remaining, $draft),
            '%{excess}' => $this->format($context, $value, $draft),
            '%{currency}' => $this->currency($context, $draft),
        ]);
    }

    /**
     * @return list<array{text: string, callback: string, row?: int}>
     */
    private function rowButtons(TelegramFamilyMemberContext $context, ExpenseDraft $draft): array
    {
        $names = $this->draftScreen->categoryNames($context);
        $buttons = [];
        foreach ($draft->categoryAllocations as $index => $allocation) {
            $category = $names[$allocation->categoryId->toRfc4122()] ?? $this->trans($context, 'expense.add.category.unavailable_generic');
            $buttons[] = [
                'text' => $this->trans($context, 'expense.add.split.edit', ['%{category}' => $category]),
                'callback' => $this->callbackData->forDraft($draft, CallbackActions::EXPENSE_SPLIT_EDIT_ACTION_PREFIX . $index),
                'row' => $index,
            ];
            $buttons[] = [
                'text' => $this->trans($context, 'expense.add.split.remove'),
                'callback' => $this->callbackData->forDraft($draft, CallbackActions::EXPENSE_SPLIT_REMOVE_ACTION_PREFIX . $index),
                'row' => $index,
            ];
        }

        return $buttons;
    }

    /**
     */
    private function hasRemaining(ExpenseAllocationTotals $totals, ExpenseDraft $draft): bool
    {
        return count($draft->categoryAllocations) < $this->maxRows
            && bccomp($totals->remaining, '0', $totals->precision) > 0;
    }

    /**
     * @return array{text: string, callback: string}
     */
    private function button(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        string $key,
        string $action,
        ?string $amount = null
    ): array {
        $parameters = $amount === null ? [] : [
            '%{amount}' => $amount,
            '%{currency}' => $this->currency($context, $draft),
        ];

        return [
            'text' => $this->trans($context, $key, $parameters),
            'callback' => $this->callbackData->forDraft($draft, $action),
        ];
    }

    private function format(
        TelegramFamilyMemberContext $context,
        string $amount,
        ExpenseDraft $draft
    ): string
    {
        return $this->amountFormatter->formatNumber(
            $amount,
            $this->currency($context, $draft),
            $context->language
        );
    }

    private function currency(TelegramFamilyMemberContext $context, ExpenseDraft $draft): string
    {
        return $this->calculator->currency($context, $draft);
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
}
