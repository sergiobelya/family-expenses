<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Expense\Domain\ExpenseDraft;
use App\Expense\Domain\ExpenseDraftStep;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;

final readonly class ExpenseSplitEditorStep implements AddExpenseStepInterface
{
    public function __construct(
        private ExpenseSplitEditorCallbackRouter $callbackRouter,
        private ExpenseSplitEditorInputHandler $inputHandler,
        private ExpenseSplitEditorScreen $screen,
        private ExpenseDraftScreen $draftScreen,
    ) {
    }

    public function supports(ExpenseDraft $draft): bool
    {
        return in_array($draft->currentStep, [
            ExpenseDraftStep::SPLIT,
            ExpenseDraftStep::SPLIT_PICK_CATEGORY,
            ExpenseDraftStep::SPLIT_SEARCH,
            ExpenseDraftStep::SPLIT_AMOUNT,
        ], true);
    }

    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft
    ): ExpenseDraft {
        if ($update->callbackData !== null) {
            return $this->callbackRouter->handle($update, $context, $draft);
        }
        if ($update->text !== null && in_array($draft->currentStep, [ExpenseDraftStep::SPLIT_SEARCH, ExpenseDraftStep::SPLIT_AMOUNT], true)) {
            return $this->inputHandler->handle($context, $draft, $update->text);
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
        return $this->screen->render($context, $draft, $messageId, $errorKey);
    }
}
