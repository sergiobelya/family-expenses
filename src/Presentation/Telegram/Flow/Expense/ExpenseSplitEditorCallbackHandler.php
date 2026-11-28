<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\CategoryId;
use App\Expense\Domain\ExpenseDraft;
use App\Expense\Domain\ExpenseDraftAllocation;
use App\Expense\Domain\ExpenseDraftStep;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseSplitEditorCallbackHandler
{
    public function __construct(
        private ExpenseSplitEditorScreen $screen,
        private ExpenseCategoryCreationInterface $creationHandoff,
        private ExpenseDraftScreen $draftScreen,
        private ExpenseSplitCalculator $calculator,
        private ExpenseSplitAllocationValidation $allocationValidation,
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
    ) {
    }

    public function selectCategory(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        CategoryId $categoryId
    ): ExpenseDraft {
        if (!array_key_exists($categoryId->toRfc4122(), $this->draftScreen->categoryNames($context))) {
            return $this->renderError($context, $draft, 'expense.add.category.unavailable_generic');
        }
        $existingRow = $this->calculator->rowIndexForCategory($draft, $categoryId);
        if ($existingRow !== null) {
            return $this->editAllocation($context, $draft, $categoryId, $existingRow);
        }
        if (!$this->allocationValidation->canAddRow($draft)) {
            return $this->renderError($context, $draft, 'expense.add.split.error.limit');
        }
        $row = count($draft->categoryAllocations);
        $useRemaining = $draft->categoryFlow->useRemaining;
        $draft->setCategoryFlowState(null, 0, $categoryId, $row, $useRemaining);
        if ($useRemaining) {
            return $this->useRemaining($context, $draft);
        }
        $draft->setStep(ExpenseDraftStep::SPLIT_AMOUNT, 'split_amount', 'split_new');
        $this->screen->render($context, $draft, $draft->cardMessageId);

        return $draft;
    }

    private function editAllocation(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        CategoryId $categoryId,
        int $row
    ): ExpenseDraft {
        $draft->setCategoryFlowState(null, 0, $categoryId, $row);
        $draft->setStep(ExpenseDraftStep::SPLIT_AMOUNT, 'split_amount', 'split_edit');
        $this->screen->render($context, $draft, $draft->cardMessageId);

        return $draft;
    }

    private function renderError(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        string $errorKey
    ): ExpenseDraft {
        $this->screen->render($context, $draft, $draft->cardMessageId, $errorKey);

        return $draft;
    }

    public function saveTargetAmount(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        string $amount
    ): ExpenseDraft {
        $categoryId = $draft->categoryFlow->targetCategoryId;
        $row = $draft->categoryFlow->targetRow;
        if ($categoryId === null || $row === null || $row > count($draft->categoryAllocations)) {
            $this->screen->render($context, $draft, $draft->cardMessageId, 'expense.add.split.error.incomplete');
            return $draft;
        }
        $allocations = $draft->categoryAllocations;
        $entry = new ExpenseDraftAllocation($categoryId, $amount);
        if ($row === count($allocations)) {
            $allocations[] = $entry;
        } else {
            $allocations[$row] = $entry;
        }
        $draft->setCategoryAllocations(array_values($allocations));
        $draft->setCategoryFlowState(null, 0);
        $draft->setStep(ExpenseDraftStep::SPLIT);
        $this->screen->renderEditor($context, $draft, $draft->cardMessageId);

        return $draft;
    }

    public function finish(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft
    ): ExpenseDraft {
        $errorKey = $this->allocationValidation->errorKey($context, $draft);
        if ($errorKey !== null) {
            $this->answer($update, $errorKey, $context);
            $this->screen->renderEditor($context, $draft, $draft->cardMessageId, $errorKey);
            return $draft;
        }
        $this->answer($update);
        $draft->setStep(ExpenseDraftStep::REVIEW);
        $this->draftScreen->renderReviewSummary($context, $draft, $draft->cardMessageId);

        return $draft;
    }

    public function openPicker(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        bool $useRemaining
    ): ExpenseDraft {
        if (!$this->allocationValidation->canAddRow($draft)) {
            $this->screen->renderEditor($context, $draft, $draft->cardMessageId);
            return $draft;
        }
        $draft->setCategoryFlowState(null, 0, useRemaining: $useRemaining);
        $draft->setStep(ExpenseDraftStep::SPLIT_PICK_CATEGORY, 'split_pick_category');
        $this->screen->render($context, $draft, $draft->cardMessageId);

        return $draft;
    }

    public function openSearch(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft
    ): ExpenseDraft {
        $draft->setCategoryFlowState(null, 0, useRemaining: $draft->categoryFlow->useRemaining);
        $draft->setStep(ExpenseDraftStep::SPLIT_SEARCH, 'split_search');
        $this->screen->render($context, $draft, $draft->cardMessageId);

        return $draft;
    }

    public function backToPicker(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft
    ): ExpenseDraft {
        $draft->setCategoryFlowState(null, 0, useRemaining: $draft->categoryFlow->useRemaining);
        $draft->setStep(ExpenseDraftStep::SPLIT_PICK_CATEGORY, 'split_pick_category');
        $this->screen->render($context, $draft, $draft->cardMessageId);

        return $draft;
    }

    public function backToEditor(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft
    ): ExpenseDraft {
        $draft->setCategoryFlowState(null, 0);
        $draft->setStep(ExpenseDraftStep::SPLIT);
        $this->screen->renderEditor($context, $draft, $draft->cardMessageId);

        return $draft;
    }

    public function backToCategory(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft
    ): ExpenseDraft {
        $draft->setCategoryFlowState(null, 0);
        $draft->setStep(ExpenseDraftStep::CATEGORY, returnStep: $draft->returnStep);
        $this->screen->renderCategoryPicker($context, $draft, $draft->cardMessageId);

        return $draft;
    }

    public function useRemaining(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft
    ): ExpenseDraft {
        $totals = $this->calculator->totals($context, $draft);
        if (bccomp($totals->remaining, '0', $totals->precision) <= 0) {
            $this->screen->render($context, $draft, $draft->cardMessageId, 'expense.add.split.error.remaining');
            return $draft;
        }

        return $this->saveTargetAmount($context, $draft, $totals->remaining);
    }

    public function removeRow(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        string $action
    ): ExpenseDraft {
        $row = $this->calculator->actionIndex($action, CallbackActions::EXPENSE_SPLIT_REMOVE_ACTION_PREFIX);
        if ($row === null || !isset($draft->categoryAllocations[$row])) {
            return $draft;
        }
        $allocations = $draft->categoryAllocations;
        array_splice($allocations, $row, 1);
        $draft->setCategoryAllocations($allocations);
        $draft->setCategoryFlowState(null, 0);
        $draft->setStep(ExpenseDraftStep::SPLIT);
        $this->screen->renderEditor($context, $draft, $draft->cardMessageId);

        return $draft;
    }

    public function editRow(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        string $action
    ): ExpenseDraft {
        $row = $this->calculator->actionIndex($action, CallbackActions::EXPENSE_SPLIT_EDIT_ACTION_PREFIX);
        if ($row === null || !isset($draft->categoryAllocations[$row])) {
            return $draft;
        }
        $categoryId = $draft->categoryAllocations[$row]->categoryId;
        $draft->setCategoryFlowState(null, 0, $categoryId, $row);
        $draft->setStep(ExpenseDraftStep::SPLIT_AMOUNT, 'split_amount', 'split_edit');
        $this->screen->render($context, $draft, $draft->cardMessageId);

        return $draft;
    }

    public function showPage(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        string $action
    ): ExpenseDraft {
        $page = substr($action, strlen(CallbackActions::EXPENSE_CATEGORY_PAGE_ACTION_PREFIX));
        if (ctype_digit($page)) {
            $draft->setCategoryFlowState(
                $draft->categoryFlow->searchQuery,
                (int) $page,
                $draft->categoryFlow->targetCategoryId,
                $draft->categoryFlow->targetRow,
                $draft->categoryFlow->useRemaining
            );
            $this->screen->render($context, $draft, $draft->cardMessageId);
        }

        return $draft;
    }

    public function createCategory(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ?string $prefill = null
    ): ExpenseDraft {
        $this->creationHandoff->start($context, $draft, $prefill);

        return $draft;
    }

    private function answer(
        TelegramUpdate $update,
        ?string $messageKey = null,
        ?TelegramFamilyMemberContext $context = null
    ): void {
        if ($update->callbackQueryId === null) {
            return;
        }
        $text = $messageKey === null || $context === null
            ? null
            : $this->translator->trans($messageKey, [], null, $context->language);
        $this->telegramClient->answerCallbackQuery($update->callbackQueryId, $text);
    }
}
