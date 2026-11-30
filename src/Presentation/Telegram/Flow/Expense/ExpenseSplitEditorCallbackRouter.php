<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseSplitEditorCallbackRouter
{
    public function __construct(
        private ExpenseSplitEditorCallbackHandler $callbackHandler,
        private ExpenseDraftCallbackData $callbackData,
        private ExpenseSplitCalculator $calculator,
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
    ) {}

    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draft,
    ): ExpenseDraftSession {
        $callback = $this->callbackData->parse($update->callbackData ?? '');
        if ($callback === null) {
            $this->answer($update, $context, 'expense.add.callback.stale');
            return $draft;
        }
        if ($callback['action'] === CallbackActions::EXPENSE_SPLIT_DONE_ACTION) {
            return $this->callbackHandler->finish($update, $context, $draft);
        }
        $this->answer($update, $context);

        return $this->routeAction($update, $context, $draft, $callback['action']);
    }

    private function routeAction(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $action,
    ): ExpenseDraftSession {
        $categoryId = $this->callbackData->categoryIdFromAction($action);
        if ($categoryId !== null) {
            return $this->callbackHandler->selectCategory($context, $draftSession, $categoryId);
        }
        if (in_array($action, [CallbackActions::EXPENSE_SPLIT_ADD_ACTION, CallbackActions::EXPENSE_SPLIT_ADD_REMAINING_ACTION], true)) {
            return $this->callbackHandler->openPicker(
                $context,
                $draftSession,
                $action === CallbackActions::EXPENSE_SPLIT_ADD_REMAINING_ACTION,
            );
        }
        if ($action === CallbackActions::EXPENSE_SPLIT_BACK_ACTION) {
            return $this->callbackHandler->backToCategory($context, $draftSession);
        }
        if (in_array($action, [CallbackActions::EXPENSE_SPLIT_AMOUNT_BACK_ACTION, CallbackActions::EXPENSE_SPLIT_PICK_BACK_ACTION], true)) {
            return $this->callbackHandler->backToEditor($context, $draftSession);
        }

        return $this->routePickerAction($update, $context, $draftSession, $action);
    }

    private function routePickerAction(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $action,
    ): ExpenseDraftSession {
        if ($action === CallbackActions::EXPENSE_SPLIT_SEARCH_ACTION) {
            return $this->callbackHandler->openSearch($context, $draftSession);
        }
        if ($action === CallbackActions::EXPENSE_SPLIT_SEARCH_BACK_ACTION) {
            return $this->callbackHandler->backToPicker($context, $draftSession);
        }
        if ($action === CallbackActions::EXPENSE_SPLIT_USE_REMAINING_ACTION) {
            return $this->callbackHandler->useRemaining($context, $draftSession);
        }
        if ($action === CallbackActions::EXPENSE_CATEGORY_CREATE_ACTION) {
            return $this->callbackHandler->createCategory($context, $draftSession);
        }
        if ($action === CallbackActions::EXPENSE_CATEGORY_CREATE_QUERY_ACTION) {
            return $this->callbackHandler->createCategory(
                $context,
                $draftSession,
                $draftSession->interaction->categoryFlow->searchQuery,
            );
        }

        return $this->routeRowAction($update, $context, $draftSession, $action);
    }

    private function routeRowAction(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $action,
    ): ExpenseDraftSession {
        if (str_starts_with($action, CallbackActions::EXPENSE_CATEGORY_PAGE_ACTION_PREFIX)) {
            return $this->callbackHandler->showPage($context, $draftSession, $action);
        }
        $removeIndex = $this->calculator->actionIndex($action, CallbackActions::EXPENSE_SPLIT_REMOVE_ACTION_PREFIX);
        if ($removeIndex !== null) {
            return $this->callbackHandler->removeRow($context, $draftSession, $action);
        }
        $editIndex = $this->calculator->actionIndex($action, CallbackActions::EXPENSE_SPLIT_EDIT_ACTION_PREFIX);
        if ($editIndex !== null) {
            return $this->callbackHandler->editRow($context, $draftSession, $action);
        }
        return $draftSession;
    }

    private function answer(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?string $messageKey = null,
    ): void {
        if ($update->callbackQueryId === null) {
            return;
        }
        $text = $messageKey === null ? null : $this->translator->trans($messageKey, [], null, $context->language);
        $this->telegramClient->answerCallbackQuery($update->callbackQueryId, $text);
    }
}
