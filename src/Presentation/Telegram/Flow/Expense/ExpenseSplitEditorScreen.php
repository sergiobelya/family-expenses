<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Expense\Application\Validation\ExpenseAllocationCountValidator;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationTotals;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseSplitEditorScreen
{
    public function __construct(
        private ExpenseCategoryPickerScreen $pickerScreen,
        private ExpenseDraftScreen $draftScreen,
        private ExpenseDraftCallbackData $callbackData,
        private ExpenseSplitCalculator $calculator,
        private MoneyAmountFormatter $amountFormatter,
        private ExpenseAllocationCountValidator $allocationCountValidator,
        private TranslatorInterface $translator,
    ) {}

    public function render(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?int $messageId,
        ?string $errorKey = null,
        ?string $errorText = null,
        ?string $notice = null,
    ): int {
        if (in_array($draftSession->interaction->currentStep, [
            ExpenseDraftStep::SPLIT_PICK_CATEGORY,
            ExpenseDraftStep::SPLIT_SEARCH], true)
        ) {
            return $this->pickerScreen->render($context, $draftSession, $messageId, $errorKey);
        }
        if ($draftSession->interaction->currentStep === ExpenseDraftStep::SPLIT_AMOUNT) {
            return $this->renderAmountPrompt($context, $draftSession, $messageId, $errorKey, $errorText);
        }

        return $this->renderEditor($context, $draftSession, $messageId, $errorKey, $errorText, $notice);
    }

    public function renderEditor(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?int $messageId,
        ?string $errorKey = null,
        ?string $errorText = null,
        ?string $notice = null,
    ): int {
        $totals = $this->calculator->totals($context, $draftSession);
        return $this->draftScreen->renderFlowStep(
            $context,
            $draftSession,
            $messageId,
            $this->editorPrompt($context, $draftSession, $totals, $notice),
            $this->editorButtons($context, $draftSession, $totals),
            $errorKey,
            $errorText,
        );
    }

    public function renderCategoryPicker(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?int $messageId,
        ?string $errorKey = null,
    ): int {
        return $this->pickerScreen->render($context, $draftSession, $messageId, $errorKey);
    }

    private function renderAmountPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?int $messageId,
        ?string $errorKey,
        ?string $errorText,
    ): int {
        return $this->draftScreen->renderFlowStep(
            $context,
            $draftSession,
            $messageId,
            $this->amountPromptText($context, $draftSession),
            $this->amountPromptButtons($context, $draftSession),
            $errorKey,
            $errorText,
        );
    }

    private function editorPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ExpenseAllocationTotals $totals,
        ?string $notice,
    ): string {
        $notices = array_filter([
            $notice,
            !$this->allocationCountValidator->canAdd(count($draftSession->draft->categoryAllocations))
                ? $this->trans($context, 'expense.add.split.error.limit')
                : null,
        ]);
        $prompt = $this->summaryPrompt($context, $draftSession, $totals);

        return $notices === [] ? $prompt : implode("\n\n", $notices) . "\n\n" . $prompt;
    }

    /**
     * @return list<array{text: string, callback: string, row?: int}>
     */
    private function editorButtons(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ExpenseAllocationTotals $totals,
    ): array {
        $buttons = $this->rowButtons($context, $draftSession);
        if ($this->allocationCountValidator->canAdd(count($draftSession->draft->categoryAllocations))) {
            $buttons[] = $this->button($context, $draftSession, 'expense.add.split.add', CallbackActions::EXPENSE_SPLIT_ADD_ACTION);
        }
        if ($this->hasRemaining($totals, $draftSession)) {
            $buttons[] = $this->button(
                $context,
                $draftSession,
                'expense.add.split.add_remaining',
                CallbackActions::EXPENSE_SPLIT_ADD_REMAINING_ACTION,
                $this->format($context, $totals->remaining, $draftSession),
            );
        }
        $buttons[] = $this->button($context, $draftSession, 'expense.add.split.done', CallbackActions::EXPENSE_SPLIT_DONE_ACTION);
        $buttons[] = $this->button($context, $draftSession, 'expense.add.split.back', CallbackActions::EXPENSE_SPLIT_BACK_ACTION);

        return $this->assignActionRows($buttons, count($draftSession->draft->categoryAllocations));
    }

    /**
     * @param list<array{text: string, callback: string, row?: int}> $buttons
     * @return list<array{text: string, callback: string, row?: int}>
     */
    private function assignActionRows(array $buttons, int $firstRow): array
    {
        foreach ($buttons as $index => $button) {
            if (!isset($button['row'])) {
                $buttons[$index]['row'] = $firstRow++;
            }
        }

        return $buttons;
    }

    private function amountPromptText(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): string
    {
        $targetRow = $session->interaction->categoryFlow->targetRow;
        $excludedRow = $session->interaction->returnStep === 'split_edit' ? $targetRow : null;
        $totals = $this->calculator->totals($context, $session, $excludedRow);
        $categoryNames = $this->draftScreen->categoryNames($context);
        $categoryId = $session->interaction->categoryFlow->targetCategoryId?->toRfc4122() ?? '';
        $category = $categoryNames[$categoryId] ?? $this->trans($context, 'expense.add.category.unavailable_generic');

        return $this->trans($context, 'expense.add.split.enter_amount', [
            '%{category_name}' => $this->escape($category),
            '%{remaining}' => $this->format($context, $totals->remaining, $session),
            '%{currency}' => $this->currency($context, $session),
        ]);
    }

    /**
     * @return list<array{text: string, callback: string}>
     */
    private function amountPromptButtons(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draft,
    ): array {
        $totals = $this->calculator->totals($context, $draft);
        $buttons = [];
        if ($draft->interaction->categoryFlow->targetRow === count($draft->draft->categoryAllocations)
            && $this->hasRemaining($totals, $draft)) {
            $buttons[] = $this->button(
                $context,
                $draft,
                'expense.add.split.use_remaining',
                CallbackActions::EXPENSE_SPLIT_USE_REMAINING_ACTION,
                $this->format($context, $totals->remaining, $draft),
            );
        }
        $buttons[] = $this->button($context, $draft, 'expense.add.split.back', CallbackActions::EXPENSE_SPLIT_AMOUNT_BACK_ACTION);

        return $buttons;
    }

    private function summaryPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ExpenseAllocationTotals $totals,
    ): string {
        $key = bccomp($totals->excess, '0', $totals->precision) > 0
            ? 'expense.add.split.summary_over'
            : 'expense.add.split.summary';
        $value = $totals->excess;

        return $this->trans($context, 'expense.add.split.title') . "\n"
            . $this->trans($context, $key, [
                '%{amount}' => $this->format($context, $totals->total, $draftSession),
                '%{allocated}' => $this->format($context, $totals->allocated, $draftSession),
                '%{remaining}' => $this->format($context, $totals->remaining, $draftSession),
                '%{excess}' => $this->format($context, $value, $draftSession),
                '%{currency}' => $this->currency($context, $draftSession),
            ]);
    }

    /**
     * @return list<array{text: string, callback: string, row?: int}>
     */
    private function rowButtons(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): array
    {
        $names = $this->draftScreen->categoryNames($context);
        $buttons = [];
        foreach ($session->draft->categoryAllocations as $index => $allocation) {
            $category = $names[$allocation->categoryId->toRfc4122()] ?? $this->trans($context, 'expense.add.category.unavailable_generic');
            $buttons[] = [
                'text' => $this->trans($context, 'expense.add.split.edit', ['%{category}' => $category]),
                'callback' => $this->callbackData->forDraftSession($session, CallbackActions::EXPENSE_SPLIT_EDIT_ACTION_PREFIX . $index),
                'row' => $index,
            ];
            $buttons[] = [
                'text' => $this->trans($context, 'expense.add.split.remove'),
                'callback' => $this->callbackData->forDraftSession($session, CallbackActions::EXPENSE_SPLIT_REMOVE_ACTION_PREFIX . $index),
                'row' => $index,
            ];
        }

        return $buttons;
    }

    private function hasRemaining(ExpenseAllocationTotals $totals, ExpenseDraftSession $draftSession): bool
    {
        return $this->allocationCountValidator->canAdd(count($draftSession->draft->categoryAllocations))
            && bccomp($totals->remaining, '0', $totals->precision) > 0;
    }

    /**
     * @return array{text: string, callback: string}
     */
    private function button(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $key,
        string $action,
        ?string $amount = null,
    ): array {
        $parameters = $amount === null ? [] : [
            '%{amount}' => $amount,
            '%{currency}' => $this->currency($context, $draftSession),
        ];

        return [
            'text' => $this->trans($context, $key, $parameters),
            'callback' => $this->callbackData->forDraftSession($draftSession, $action),
        ];
    }

    private function format(
        TelegramFamilyMemberContext $context,
        string $amount,
        ExpenseDraftSession $draft,
    ): string {
        return $this->amountFormatter->formatNumber(
            $amount,
            $this->currency($context, $draft),
            $context->language,
        );
    }

    private function currency(TelegramFamilyMemberContext $context, ExpenseDraftSession $draftSession): string
    {
        return $this->calculator->currency($context, $draftSession);
    }

    /** @param array<string, string> $parameters */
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
