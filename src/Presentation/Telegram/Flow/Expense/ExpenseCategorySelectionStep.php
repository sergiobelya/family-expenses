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

final readonly class ExpenseCategorySelectionStep implements AddExpenseStepInterface
{
    public function __construct(
        private ExpenseCategoryPickerScreen $pickerScreen,
        private ExpenseSplitEditorScreen $splitScreen,
        private ExpenseAmountScreen $amountScreen,
        private ExpenseCategoryCreationInterface $creationHandoff,
        private ExpenseDraftScreen $draftScreen,
        private ExpenseDraftCallbackData $callbackData,
        private TelegramApiClientInterface $telegramClient,
    ) {
    }

    public function supports(ExpenseDraft $draft): bool
    {
        return in_array($draft->currentStep, [ExpenseDraftStep::CATEGORY, ExpenseDraftStep::CATEGORY_SEARCH], true);
    }

    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft
    ): ExpenseDraft {
        if ($update->callbackData !== null) {
            return $this->handleCallback($update, $context, $draft);
        }
        if ($draft->currentStep === ExpenseDraftStep::CATEGORY_SEARCH && $update->text !== null) {
            return $this->handleSearchInput($context, $draft, $update->text);
        }

        $this->draftScreen->showUnexpectedInput($context, $draft);

        return $draft;
    }

    public function render(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ?int $messageId,
        ?string $errorKey = null
    ): int {
        return $this->pickerScreen->render($context, $draft, $messageId, $errorKey);
    }

    private function handleSearchInput(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        string $text
    ): ExpenseDraft {
        $query = trim($text);
        $draft->setCategoryFlowState($query === '' ? null : $query, 0);
        $this->pickerScreen->render(
            $context,
            $draft,
            $draft->cardMessageId,
            $query === '' ? 'expense.add.category.search.empty' : null
        );

        return $draft;
    }

    private function handleCallback(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft
    ): ExpenseDraft {
        if ($update->callbackQueryId !== null) {
            $this->telegramClient->answerCallbackQuery($update->callbackQueryId);
        }
        $callback = $this->callbackData->parse($update->callbackData ?? '');
        if ($callback === null) {
            return $draft;
        }

        $categoryId = $this->callbackData->categoryIdFromAction($callback['action']);
        if ($categoryId !== null) {
            return $this->selectCategory($context, $draft, $categoryId);
        }
        return $this->handleAction($context, $draft, $callback['action']);
    }

    private function handleAction(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        string $action
    ): ExpenseDraft {
        if ($action === CallbackActions::EXPENSE_CATEGORY_CONTINUE_ACTION) {
            return $this->continueDefault($context, $draft);
        }
        if ($action === CallbackActions::EXPENSE_CATEGORY_SEARCH_ACTION) {
            return $this->openSearch($context, $draft);
        }
        if ($action === CallbackActions::EXPENSE_CATEGORY_SEARCH_BACK_ACTION) {
            return $this->showCategoryList($context, $draft);
        }
        return $this->handleCategoryAction($context, $draft, $action);
    }

    private function handleCategoryAction(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        string $action
    ): ExpenseDraft {
        if ($action === CallbackActions::EXPENSE_CATEGORY_SPLIT_ACTION) {
            return $this->startSplit($context, $draft);
        }
        if ($action === CallbackActions::EXPENSE_CATEGORY_BACK_ACTION) {
            return $this->back($context, $draft);
        }
        return $this->handleCreationAction($context, $draft, $action);
    }

    private function handleCreationAction(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        string $action
    ): ExpenseDraft {
        if ($action === CallbackActions::EXPENSE_CATEGORY_CREATE_ACTION) {
            $this->creationHandoff->start($context, $draft);
        } elseif ($action === CallbackActions::EXPENSE_CATEGORY_CREATE_QUERY_ACTION) {
            $this->creationHandoff->start($context, $draft, $draft->categoryFlow->searchQuery);
        } elseif (str_starts_with($action, CallbackActions::EXPENSE_CATEGORY_PAGE_ACTION_PREFIX)) {
            return $this->showPage($context, $draft, $action);
        }

        return $draft;
    }

    private function selectCategory(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        CategoryId $categoryId
    ): ExpenseDraft {
        if (!array_key_exists($categoryId->toRfc4122(), $this->draftScreen->categoryNames($context))) {
            $this->pickerScreen->render($context, $draft, $draft->cardMessageId, 'expense.add.category.unavailable_generic');
            return $draft;
        }
        if ($draft->amount === null) {
            $this->pickerScreen->render($context, $draft, $draft->cardMessageId, 'expense.add.category.unavailable_generic');
            return $draft;
        }

        $draft->setCategoryAllocations([new ExpenseDraftAllocation($categoryId, $draft->amount)]);
        $draft->setCategoryFlowState(null, 0);
        $draft->setStep(ExpenseDraftStep::REVIEW);
        $this->draftScreen->renderReviewSummary($context, $draft, $draft->cardMessageId);

        return $draft;
    }

    private function continueDefault(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft
    ): ExpenseDraft {
        if ($draft->defaultCategoryId === null) {
            $this->pickerScreen->render($context, $draft, $draft->cardMessageId, 'expense.add.category.unavailable_generic');
            return $draft;
        }

        return $this->selectCategory($context, $draft, $draft->defaultCategoryId);
    }

    private function openSearch(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft
    ): ExpenseDraft {
        $draft->setCategoryFlowState(null, 0);
        $draft->setStep(ExpenseDraftStep::CATEGORY_SEARCH, 'category_search');
        $this->pickerScreen->render($context, $draft, $draft->cardMessageId);

        return $draft;
    }

    private function showCategoryList(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft
    ): ExpenseDraft {
        $draft->setCategoryFlowState(null, 0);
        $draft->setStep(ExpenseDraftStep::CATEGORY);
        $this->pickerScreen->render($context, $draft, $draft->cardMessageId);

        return $draft;
    }

    private function startSplit(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft
    ): ExpenseDraft {
        if ($draft->categoryAllocations === []) {
            $draft->setCategoryAllocations([], false);
        }
        $draft->setCategoryFlowState(null, 0);
        $draft->setStep(ExpenseDraftStep::SPLIT, returnStep: $draft->returnStep);
        $this->splitScreen->renderEditor($context, $draft, $draft->cardMessageId);

        return $draft;
    }

    private function back(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft
    ): ExpenseDraft {
        if ($draft->returnStep === 'review') {
            $draft->setStep(ExpenseDraftStep::REVIEW);
            $this->draftScreen->renderReviewSummary($context, $draft, $draft->cardMessageId);
            return $draft;
        }
        $draft->setStep(ExpenseDraftStep::AMOUNT, 'amount');
        $this->amountScreen->renderAmount($context, $draft, $draft->cardMessageId);

        return $draft;
    }

    private function showPage(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        string $action
    ): ExpenseDraft {
        $page = substr($action, strlen(CallbackActions::EXPENSE_CATEGORY_PAGE_ACTION_PREFIX));
        if (!ctype_digit($page)) {
            return $draft;
        }
        $draft->setCategoryFlowState(
            $draft->categoryFlow->searchQuery,
            (int) $page,
            $draft->categoryFlow->targetCategoryId,
            $draft->categoryFlow->targetRow,
            $draft->categoryFlow->useRemaining
        );
        $this->pickerScreen->render($context, $draft, $draft->cardMessageId);

        return $draft;
    }
}
