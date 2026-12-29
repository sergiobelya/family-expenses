<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Expense\Application\ExpenseDraftService;
use App\Expense\Application\Draft\ExpenseDraftStatus;
use App\Expense\Domain\ValueObject\ExpenseSaveAttemptStatus;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\FamilyContextFlowHandlerInterface;
use App\Presentation\Telegram\Keyboard\MainMenuKeyboard;

/**
 * Handles the Add Expense Telegram flow (AE-00 through AE-18).
 *
 * This is the entry point for the expense creation wizard. It routes Telegram
 * updates and delegates draft entry and card rendering to focused services.
 */
final readonly class AddExpenseFlowHandler implements FamilyContextFlowHandlerInterface
{
    public function __construct(
        private ExpenseDraftEntry $draftEntry,
        private ExpenseDraftCard $draftCard,
        private ExpenseDraftScreen $screen,
        private AddExpenseStepRouter $stepRouter,
        private ExpenseDraftService $draftService,
        private ExpenseDraftInteractionStateRepositoryInterface $interactionStateRepository,
        private MainMenuKeyboard $mainMenuKeyboard,
        private ExpenseDraftReplyKeyboardUpdater $replyKeyboardUpdater,
        private ExpenseSaveScreen $saveScreen,
        private ExpenseDraftCallbackHandler $callbackHandler,
    ) {}

    #[\Override]
    public function supports(TelegramUpdate $update, TelegramUserContext $context, ?UserInteractionState $state = null): bool
    {
        if (str_starts_with($update->callbackData ?? '', CallbackActions::EXPENSE_PREFIX)) {
            return true;
        }

        if ($context instanceof TelegramFamilyMemberContext && $this->entryIntent($update->text, $context) !== null) {
            return true;
        }

        if (!$context instanceof TelegramFamilyMemberContext || !$update->isMessage()) {
            return false;
        }

        if (
            $update->text !== null
            && (
                str_starts_with(trim($update->text), '/')
                || $this->mainMenuKeyboard->isMenuButton($update->text)
            )
        ) {
            return false;
        }

        if ($state !== null) {
            return false;
        }

        $draft = $this->draftService->findDraft($context->user->getId(), $context->activeFamily->familyId);

        return $draft !== null
            && in_array(
                $draft->status,
                [ExpenseDraftStatus::ACTIVE, ExpenseDraftStatus::SAVING, ExpenseDraftStatus::SAVE_UNKNOWN],
                true,
            )
            && !$draft->isExpired();
    }

    #[\Override]
    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?UserInteractionState $state = null,
    ): void {
        if ($update->isCallbackQuery()) {
            $this->callbackHandler->handle(
                $update,
                $context,
                $this->draftEntry->findDraft($context),
            );
            return;
        }

        $intent = $this->entryIntent($update->text, $context);
        if ($intent !== null) {
            $this->draftEntry->startOrResume($context, $intent, $update->updateId);
            return;
        }

        $session = $this->draftEntry->findDraft($context);
        if ($session === null) {
            return;
        }
        $draft = $session->draft;

        if ($draft->isExpired()) {
            $this->draftService->removeDraft(
                $context->user->getId(),
                $context->activeFamily->familyId,
                $draft->persistenceRevision,
            );
            $this->screen->showExpired($context, null, null, null);
            $this->replyKeyboardUpdater->update($context, false);
            return;
        }

        if (in_array($draft->status, [ExpenseDraftStatus::SAVING, ExpenseDraftStatus::SAVE_UNKNOWN], true)) {
            $this->reconcileSaveState($update->updateId, $context, $session);
            return;
        }

        if ($draft->status !== ExpenseDraftStatus::ACTIVE) {
            return;
        }

        if ($session->interaction->awaitingInput !== null && $update->text === null) {
            $this->draftCard->render(
                $context,
                $session,
                $session->interaction->cardMessageId,
                'expense.add.input.not_text',
                $update->updateId,
            );
            return;
        }

        $step = $this->stepRouter->resolve($session);
        if ($step !== null) {
            $updatedSession = $step->handle($update, $context, $session);
            if ($updatedSession->draft->status !== ExpenseDraftStatus::DISCARDED) {
                $this->saveSession($context, $updatedSession);
            } else {
                $this->replyKeyboardUpdater->update($context, false);
            }
            return;
        }

        $this->screen->showUnexpectedInput($context, $session);
    }

    private function saveSession(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): void
    {
        $this->draftService->saveDraft(
            $session->draft,
            $context->user->getId(),
            $context->activeFamily->familyId,
        );
        $session->interaction->synchronizeWithDraft($session->draft->updatedAt);
        $this->interactionStateRepository->saveInteractionState(
            $session->draft,
            $session->interaction,
        );
        if ($session->draft->status === ExpenseDraftStatus::SAVED) {
            $this->replyKeyboardUpdater->refreshWithoutNotice($context, false);
        } elseif ($session->draft->status->isTerminal()) {
            $this->replyKeyboardUpdater->update($context, false);
        }
    }

    private function reconcileSaveState(
        int $updateId,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
    ): void {
        $status = $this->draftService->getSaveAttemptStatus(
            $session->draft,
            $context->user->getId(),
            $context->activeFamily->familyId,
        );
        if ($status === ExpenseSaveAttemptStatus::COMPLETED) {
            $session->draft->setStatus(ExpenseDraftStatus::SAVED);
            $session->interaction->setCardMessage($this->saveScreen->renderSuccess($context, $session));
        } elseif ($status === ExpenseSaveAttemptStatus::PENDING) {
            $session->draft->setStatus(ExpenseDraftStatus::SAVE_UNKNOWN);
            $session->interaction->setCardMessage($this->saveScreen->showSaveUnknown($context, $session));
        } else {
            $session->draft->setStatus(ExpenseDraftStatus::ACTIVE);
            $session->interaction->setStep(ExpenseDraftStep::REVIEW);
            $this->screen->renderReviewSummary(
                $context,
                $session,
                $session->interaction->cardMessageId,
                updateId: $updateId,
            );
        }
        $this->saveSession($context, $session);
    }

    private function entryIntent(?string $text, TelegramUserContext $context): ?ExpenseEntryIntent
    {
        if ($text !== null && $this->mainMenuKeyboard->isContinueExpenseButton($text, $context->language)) {
            return ExpenseEntryIntent::CONTINUE;
        }

        if ($text === '/add' || $text === $this->screen->trans('main_menu.add_expense', $context)) {
            return ExpenseEntryIntent::ADD;
        }

        return null;
    }
}
