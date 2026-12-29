<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\CategoryId;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;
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
    ) {}

    public function selectCategory(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        CategoryId $categoryId,
    ): ExpenseDraftSession {
        if (!array_key_exists($categoryId->toRfc4122(), $this->draftScreen->categoryNames($context))) {
            return $this->renderError($context, $draftSession, 'expense.add.category.unavailable_generic');
        }
        $existingRow = $this->calculator->rowIndexForCategory($draftSession->draft, $categoryId);
        if ($existingRow !== null) {
            return $this->editAllocation($context, $draftSession, $categoryId, $existingRow);
        }
        if (!$this->allocationValidation->canAddRow($draftSession->draft)) {
            return $this->renderError($context, $draftSession, 'expense.add.split.error.limit');
        }
        $row = count($draftSession->draft->categoryAllocations);
        $useRemaining = $draftSession->interaction->categoryFlow->useRemaining;
        $draftSession->interaction->setCategoryFlowState(null, 0, $categoryId, $row, $useRemaining);
        if ($useRemaining) {
            return $this->useRemaining($context, $draftSession);
        }
        $draftSession->interaction->setStep(ExpenseDraftStep::SPLIT_AMOUNT, 'split_amount', 'split_new');
        $this->screen->render($context, $draftSession, $draftSession->interaction->cardMessageId);

        return $draftSession;
    }

    private function editAllocation(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        CategoryId $categoryId,
        int $row,
    ): ExpenseDraftSession {
        $draftSession->interaction->setCategoryFlowState(null, 0, $categoryId, $row);
        $draftSession->interaction->setStep(ExpenseDraftStep::SPLIT_AMOUNT, 'split_amount', 'split_edit');
        $this->screen->render($context, $draftSession, $draftSession->interaction->cardMessageId);

        return $draftSession;
    }

    private function renderError(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $errorKey,
    ): ExpenseDraftSession {
        $this->screen->render($context, $draftSession, $draftSession->interaction->cardMessageId, $errorKey);

        return $draftSession;
    }

    public function saveTargetAmount(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $amount,
    ): ExpenseDraftSession {
        $categoryId = $draftSession->interaction->categoryFlow->targetCategoryId;
        $row = $draftSession->interaction->categoryFlow->targetRow;
        if ($categoryId === null || $row === null || $row > count($draftSession->draft->categoryAllocations)) {
            $this->screen->render($context, $draftSession, $draftSession->interaction->cardMessageId, 'expense.add.split.error.incomplete');
            return $draftSession;
        }
        $allocations = $draftSession->draft->categoryAllocations;
        $entry = new ExpenseAllocationData($categoryId, $amount);
        if ($row === count($allocations)) {
            $allocations[] = $entry;
        } else {
            $allocations[$row] = $entry;
        }
        $draftSession->draft->setCategoryAllocations(array_values($allocations));
        $draftSession->interaction->setCategoryFlowState(null, 0);
        $draftSession->interaction->setStep(ExpenseDraftStep::SPLIT);
        $this->screen->renderEditor($context, $draftSession, $draftSession->interaction->cardMessageId);

        return $draftSession;
    }

    public function finish(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
    ): ExpenseDraftSession {
        $errorKey = $this->allocationValidation->errorKey($context, $draftSession->draft);
        if ($errorKey !== null) {
            $this->answer($update, $errorKey, $context);
            $this->screen->renderEditor($context, $draftSession, $draftSession->interaction->cardMessageId, $errorKey);
            return $draftSession;
        }
        $this->answer($update);
        $draftSession->interaction->setStep(ExpenseDraftStep::REVIEW);
        $this->draftScreen->renderReviewSummary(
            $context,
            $draftSession,
            $draftSession->interaction->cardMessageId,
            updateId: $update->updateId,
        );

        return $draftSession;
    }

    public function openPicker(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        bool $useRemaining,
    ): ExpenseDraftSession {
        if (!$this->allocationValidation->canAddRow($draftSession->draft)) {
            $this->screen->renderEditor($context, $draftSession, $draftSession->interaction->cardMessageId);
            return $draftSession;
        }
        $draftSession->interaction->setCategoryFlowState(null, 0, useRemaining: $useRemaining);
        $draftSession->interaction->setStep(ExpenseDraftStep::SPLIT_PICK_CATEGORY, 'split_pick_category');
        $this->screen->render($context, $draftSession, $draftSession->interaction->cardMessageId);

        return $draftSession;
    }

    public function openSearch(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
    ): ExpenseDraftSession {
        $draftSession->interaction->setCategoryFlowState(null, 0, useRemaining: $draftSession->interaction->categoryFlow->useRemaining);
        $draftSession->interaction->setStep(ExpenseDraftStep::SPLIT_SEARCH, 'split_search');
        $this->screen->render($context, $draftSession, $draftSession->interaction->cardMessageId);

        return $draftSession;
    }

    public function backToPicker(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
    ): ExpenseDraftSession {
        $useRemaining = $draftSession->interaction->categoryFlow->useRemaining;
        $draftSession->interaction->setCategoryFlowState(null, 0, useRemaining: $useRemaining);
        $draftSession->interaction->setStep(ExpenseDraftStep::SPLIT_PICK_CATEGORY, 'split_pick_category');
        $this->screen->render($context, $draftSession, $draftSession->interaction->cardMessageId);

        return $draftSession;
    }

    public function backToEditor(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
    ): ExpenseDraftSession {
        $draftSession->interaction->setCategoryFlowState(null, 0);
        $draftSession->interaction->setStep(ExpenseDraftStep::SPLIT);
        $this->screen->renderEditor($context, $draftSession, $draftSession->interaction->cardMessageId);

        return $draftSession;
    }

    public function backToCategory(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
    ): ExpenseDraftSession {
        $draftSession->interaction->setCategoryFlowState(null, 0);
        $draftSession->interaction->setStep(ExpenseDraftStep::CATEGORY, returnStep: $draftSession->interaction->returnStep);
        $this->screen->renderCategoryPicker($context, $draftSession, $draftSession->interaction->cardMessageId);

        return $draftSession;
    }

    public function useRemaining(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
    ): ExpenseDraftSession {
        $totals = $this->calculator->totals($context, $draftSession->draft);
        if (bccomp($totals->remaining, '0', $totals->precision) <= 0) {
            $this->screen->render($context, $draftSession, $draftSession->interaction->cardMessageId, 'expense.add.split.error.remaining');
            return $draftSession;
        }

        return $this->saveTargetAmount($context, $draftSession, $totals->remaining);
    }

    public function removeRow(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $action,
    ): ExpenseDraftSession {
        $row = $this->calculator->actionIndex($action, CallbackActions::EXPENSE_SPLIT_REMOVE_ACTION_PREFIX);
        if ($row === null || !isset($draftSession->draft->categoryAllocations[$row])) {
            return $draftSession;
        }
        $allocations = $draftSession->draft->categoryAllocations;
        array_splice($allocations, $row, 1);
        $draftSession->draft->setCategoryAllocations($allocations);
        $draftSession->interaction->setCategoryFlowState(null, 0);
        $draftSession->interaction->setStep(ExpenseDraftStep::SPLIT);
        $this->screen->renderEditor($context, $draftSession, $draftSession->interaction->cardMessageId);

        return $draftSession;
    }

    public function editRow(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $action,
    ): ExpenseDraftSession {
        $row = $this->calculator->actionIndex($action, CallbackActions::EXPENSE_SPLIT_EDIT_ACTION_PREFIX);
        if ($row === null || !isset($draftSession->draft->categoryAllocations[$row])) {
            return $draftSession;
        }
        $categoryId = $draftSession->draft->categoryAllocations[$row]->categoryId;
        $draftSession->interaction->setCategoryFlowState(null, 0, $categoryId, $row);
        $draftSession->interaction->setStep(ExpenseDraftStep::SPLIT_AMOUNT, 'split_amount', 'split_edit');
        $this->screen->render($context, $draftSession, $draftSession->interaction->cardMessageId);

        return $draftSession;
    }

    public function showPage(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $action,
    ): ExpenseDraftSession {
        $page = substr($action, strlen(CallbackActions::EXPENSE_CATEGORY_PAGE_ACTION_PREFIX));
        if (ctype_digit($page)) {
            $draftSession->interaction->setCategoryFlowState(
                $draftSession->interaction->categoryFlow->searchQuery,
                (int) $page,
                $draftSession->interaction->categoryFlow->targetCategoryId,
                $draftSession->interaction->categoryFlow->targetRow,
                $draftSession->interaction->categoryFlow->useRemaining,
            );
            $this->screen->render($context, $draftSession, $draftSession->interaction->cardMessageId);
        }

        return $draftSession;
    }

    public function createCategory(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?string $prefill = null,
    ): ExpenseDraftSession {
        $this->creationHandoff->start($context, $draftSession, $prefill);

        return $draftSession;
    }

    private function answer(
        TelegramUpdate $update,
        ?string $messageKey = null,
        ?TelegramFamilyMemberContext $context = null,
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
