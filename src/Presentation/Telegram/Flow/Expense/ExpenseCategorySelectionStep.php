<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\CategoryId;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;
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
    ) {}

    #[\Override]
    public function supports(ExpenseDraftSession $draftSession): bool
    {
        return in_array($draftSession->interaction->currentStep, [ExpenseDraftStep::CATEGORY, ExpenseDraftStep::CATEGORY_SEARCH], true);
    }

    #[\Override]
    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
    ): ExpenseDraftSession {
        if ($update->callbackData !== null) {
            return $this->handleCallback($update, $context, $draftSession);
        }
        if ($draftSession->interaction->currentStep === ExpenseDraftStep::CATEGORY_SEARCH && $update->text !== null) {
            return $this->handleSearchInput($context, $draftSession, $update->text);
        }

        $this->draftScreen->showUnexpectedInput($context, $draftSession);

        return $draftSession;
    }

    #[\Override]
    public function render(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?int $messageId,
        ?string $errorKey = null,
    ): int {
        return $this->pickerScreen->render($context, $draftSession, $messageId, $errorKey);
    }

    private function handleSearchInput(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $text,
    ): ExpenseDraftSession {
        $query = trim($text);
        $draftSession->interaction->setCategoryFlowState($query === '' ? null : $query, 0);
        $this->pickerScreen->render(
            $context,
            $draftSession,
            $draftSession->interaction->cardMessageId,
            $query === '' ? 'expense.add.category.search.empty' : null,
        );

        return $draftSession;
    }

    private function handleCallback(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draft,
    ): ExpenseDraftSession {
        if ($update->callbackQueryId !== null) {
            $this->telegramClient->answerCallbackQuery($update->callbackQueryId);
        }
        $callback = $this->callbackData->parse($update->callbackData ?? '');
        if ($callback === null) {
            return $draft;
        }

        $categoryId = $this->callbackData->categoryIdFromAction($callback['action']);
        if ($categoryId !== null) {
            return $this->selectCategory($update->updateId, $context, $draft, $categoryId);
        }
        return $this->handleAction($update->updateId, $context, $draft, $callback['action']);
    }

    private function handleAction(
        int $updateId,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $action,
    ): ExpenseDraftSession {
        if ($action === CallbackActions::EXPENSE_CATEGORY_CONTINUE_ACTION) {
            return $this->continueDefault($updateId, $context, $draftSession);
        }
        if ($action === CallbackActions::EXPENSE_CATEGORY_SEARCH_ACTION) {
            return $this->openSearch($context, $draftSession);
        }
        if ($action === CallbackActions::EXPENSE_CATEGORY_SEARCH_BACK_ACTION) {
            return $this->showCategoryList($context, $draftSession);
        }
        return $this->handleCategoryAction($updateId, $context, $draftSession, $action);
    }

    private function handleCategoryAction(
        int $updateId,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $action,
    ): ExpenseDraftSession {
        if ($action === CallbackActions::EXPENSE_CATEGORY_SPLIT_ACTION) {
            return $this->startSplit($context, $draftSession);
        }
        if ($action === CallbackActions::EXPENSE_CATEGORY_BACK_ACTION) {
            return $this->back($updateId, $context, $draftSession);
        }
        return $this->handleCreationAction($context, $draftSession, $action);
    }

    private function handleCreationAction(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $action,
    ): ExpenseDraftSession {
        if ($action === CallbackActions::EXPENSE_CATEGORY_CREATE_ACTION) {
            $this->creationHandoff->start($context, $draftSession);
        } elseif ($action === CallbackActions::EXPENSE_CATEGORY_CREATE_QUERY_ACTION) {
            $this->creationHandoff->start($context, $draftSession, $draftSession->interaction->categoryFlow->searchQuery);
        } elseif (str_starts_with($action, CallbackActions::EXPENSE_CATEGORY_PAGE_ACTION_PREFIX)) {
            return $this->showPage($context, $draftSession, $action);
        }

        return $draftSession;
    }

    private function selectCategory(
        int $updateId,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        CategoryId $categoryId,
    ): ExpenseDraftSession {
        if (!array_key_exists($categoryId->toRfc4122(), $this->draftScreen->categoryNames($context))) {
            $this->pickerScreen->render($context, $draftSession, $draftSession->interaction->cardMessageId, 'expense.add.category.unavailable_generic');
            return $draftSession;
        }
        if ($draftSession->draft->amount === null) {
            $this->pickerScreen->render($context, $draftSession, $draftSession->interaction->cardMessageId, 'expense.add.category.unavailable_generic');
            return $draftSession;
        }

        $draftSession->draft->setCategoryAllocations([
            new ExpenseAllocationData($categoryId, $draftSession->draft->amount),
        ]);
        $draftSession->interaction->setCategoryFlowState(null, 0);
        $draftSession->interaction->setStep(ExpenseDraftStep::REVIEW);
        $this->draftScreen->renderReviewSummary(
            $context,
            $draftSession,
            $draftSession->interaction->cardMessageId,
            updateId: $updateId,
        );

        return $draftSession;
    }

    private function continueDefault(
        int $updateId,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draft,
    ): ExpenseDraftSession {
        if ($draft->draft->defaultCategoryId === null) {
            $this->pickerScreen->render($context, $draft, $draft->interaction->cardMessageId, 'expense.add.category.unavailable_generic');
            return $draft;
        }

        return $this->selectCategory($updateId, $context, $draft, $draft->draft->defaultCategoryId);
    }

    private function openSearch(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draft,
    ): ExpenseDraftSession {
        $draft->interaction->setCategoryFlowState(null, 0);
        $draft->interaction->setStep(ExpenseDraftStep::CATEGORY_SEARCH, 'category_search');
        $this->pickerScreen->render($context, $draft, $draft->interaction->cardMessageId);

        return $draft;
    }

    private function showCategoryList(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draft,
    ): ExpenseDraftSession {
        $draft->interaction->setCategoryFlowState(null, 0);
        $draft->interaction->setStep(ExpenseDraftStep::CATEGORY);
        $this->pickerScreen->render($context, $draft, $draft->interaction->cardMessageId);

        return $draft;
    }

    private function startSplit(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draft,
    ): ExpenseDraftSession {
        if ($draft->draft->categoryAllocations === []) {
            $draft->draft->setCategoryAllocations([], false);
        }
        $draft->interaction->setCategoryFlowState(null, 0);
        $draft->interaction->setStep(ExpenseDraftStep::SPLIT, returnStep: $draft->interaction->returnStep);
        $this->splitScreen->renderEditor($context, $draft, $draft->interaction->cardMessageId);

        return $draft;
    }

    private function back(
        int $updateId,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draft,
    ): ExpenseDraftSession {
        if ($draft->interaction->returnStep === 'review') {
            $draft->interaction->setStep(ExpenseDraftStep::REVIEW);
            $this->draftScreen->renderReviewSummary(
                $context,
                $draft,
                $draft->interaction->cardMessageId,
                updateId: $updateId,
            );
            return $draft;
        }
        $draft->interaction->setStep(ExpenseDraftStep::AMOUNT, 'amount');
        $this->amountScreen->renderAmount($context, $draft, $draft->interaction->cardMessageId);

        return $draft;
    }

    private function showPage(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $action,
    ): ExpenseDraftSession {
        $page = substr($action, strlen(CallbackActions::EXPENSE_CATEGORY_PAGE_ACTION_PREFIX));
        if (!ctype_digit($page)) {
            return $draftSession;
        }
        $draftSession->interaction->setCategoryFlowState(
            $draftSession->interaction->categoryFlow->searchQuery,
            (int) $page,
            $draftSession->interaction->categoryFlow->targetCategoryId,
            $draftSession->interaction->categoryFlow->targetRow,
            $draftSession->interaction->categoryFlow->useRemaining,
        );
        $this->pickerScreen->render($context, $draftSession, $draftSession->interaction->cardMessageId);

        return $draftSession;
    }
}
