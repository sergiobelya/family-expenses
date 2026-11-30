<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Expense\Application\ExpenseDraftService;
use App\Expense\Application\Draft\ExpenseDraftStatus;
use App\Expense\Domain\ValueObject\ExpenseSaveAttemptStatus;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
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
        private ExpenseDraftCallbackData $callbackData,
        private AddExpenseStepRouter $stepRouter,
        private TelegramApiClientInterface $telegramClient,
        private ExpenseDraftService $draftService,
        private ExpenseDraftInteractionStateRepositoryInterface $interactionStateRepository,
        private MainMenuKeyboard $mainMenuKeyboard,
        private ExpenseSaveScreen $saveScreen,
    ) {}

    #[\Override]
    public function supports(TelegramUpdate $update, TelegramUserContext $context): bool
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

        $draft = $this->draftService->findDraft($context->user->getId(), $context->activeFamily->getId());

        return $draft !== null
            && in_array(
                $draft->status,
                [ExpenseDraftStatus::ACTIVE, ExpenseDraftStatus::SAVING, ExpenseDraftStatus::SAVE_UNKNOWN],
                true,
            )
            && !$draft->isExpired();
    }

    #[\Override]
    public function handle(TelegramUpdate $update, TelegramFamilyMemberContext $context): void
    {
        if ($update->isCallbackQuery()) {
            $this->handleCallback($update, $context, $this->draftEntry->findDraft($context));
            return;
        }

        $intent = $this->entryIntent($update->text, $context);
        if ($intent !== null) {
            $this->draftEntry->startOrResume($context, $intent);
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
                $context->activeFamily->getId(),
                $draft->persistenceRevision,
            );
            $this->screen->showExpired($context, null, null, null);
            return;
        }

        if (in_array($draft->status, [ExpenseDraftStatus::SAVING, ExpenseDraftStatus::SAVE_UNKNOWN], true)) {
            $this->reconcileSaveState($context, $session);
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
            );
            return;
        }

        $step = $this->stepRouter->resolve($session);
        if ($step !== null) {
            $updatedSession = $step->handle($update, $context, $session);
            if ($updatedSession->draft->status !== ExpenseDraftStatus::DISCARDED) {
                $this->saveSession($context, $updatedSession);
            }
            return;
        }

        $this->screen->showUnexpectedInput($context, $session);
    }

    private function handleCallback(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?ExpenseDraftSession $session,
    ): void {
        $callbackQueryId = $update->callbackQueryId;
        if ($callbackQueryId === null) {
            return;
        }

        $callback = $this->callbackData->parse($update->callbackData ?? '');

        if ($session !== null && $session->draft->isExpired()) {
            $this->draftService->removeDraft(
                $context->user->getId(),
                $context->activeFamily->getId(),
                $session->draft->persistenceRevision,
            );
            $session = null;
        }

        $draft = $session?->draft;
        $terminalDraft = $draft !== null && $draft->status->isTerminal();
        if ($callback !== null && ($draft === null || $terminalDraft)) {
            if (
                $draft?->status === ExpenseDraftStatus::SAVED
                && $callback['action'] === CallbackActions::EXPENSE_ADD_ANOTHER_ACTION
                && $this->callbackData->matchesDraftSession($callback, $this->requireSession($session), $update)
            ) {
                $this->telegramClient->answerCallbackQuery($callbackQueryId);
                $this->draftEntry->startDraft($context);
                return;
            }
            if (
                $draft?->status === ExpenseDraftStatus::SAVED
                && $callback['action'] === CallbackActions::EXPENSE_OPEN_EXPENSE
                && $this->callbackData->matchesDraftSession($callback, $this->requireSession($session), $update)
            ) {
                $this->telegramClient->answerCallbackQuery($callbackQueryId);
                $this->telegramClient->sendMessage(
                    $context->chatId,
                    $this->screen->trans('main_menu.feature_coming_soon', $context),
                );
                return;
            }
            $messageKey = $terminalDraft
                ? 'expense.add.callback.stale'
                : 'expense.add.expired.message';

            if ($callback['action'] === CallbackActions::EXPENSE_EXPIRED_CLOSE_ACTION) {
                $this->telegramClient->answerCallbackQuery($callbackQueryId);
                $this->screen->closeExpiredCard($context, $update->callbackMessageId, $messageKey);
                return;
            }
            if ($callback['action'] === CallbackActions::EXPENSE_EXPIRED_RESTART_ACTION) {
                $this->telegramClient->answerCallbackQuery($callbackQueryId);
                $this->draftEntry->startDraft($context, $update->callbackMessageId);
                return;
            }

            $this->telegramClient->answerCallbackQuery($callbackQueryId);
            $this->screen->showExpired(
                $context,
                $update->callbackMessageId,
                $callback['token'],
                $callback['revision'],
                $messageKey,
            );
            return;
        }

        if ($draft === null || $callback === null) {
            $this->answerStaleCallback($update, $context, $session);
            return;
        }
        $session = $this->requireSession($session);

        if ($draft->status === ExpenseDraftStatus::SAVING) {
            $this->telegramClient->answerCallbackQuery(
                $callbackQueryId,
                $this->screen->trans('expense.add.save.in_progress', $context),
            );
            return;
        }

        if ($draft->status === ExpenseDraftStatus::SAVE_UNKNOWN) {
            if (
                in_array($callback['action'], [
                    CallbackActions::EXPENSE_RETRY_ACTION,
                    CallbackActions::EXPENSE_REVIEW_DRAFT_ACTION,
                    CallbackActions::EXPENSE_CANCEL,
                    CallbackActions::EXPENSE_CANCEL_YES,
                    CallbackActions::EXPENSE_CANCEL_NO,
                ], true)
                && $this->callbackData->matchesDraftSession($callback, $session, $update)
            ) {
                $step = $this->stepRouter->resolve($session);
                if ($step !== null) {
                    $updatedSession = $step->handle($update, $context, $session);
                    if ($updatedSession->draft->status !== ExpenseDraftStatus::DISCARDED) {
                        $this->saveSession($context, $updatedSession);
                    }
                    return;
                }
            }
            $this->telegramClient->answerCallbackQuery($callbackQueryId);
            $this->draftCard->showSaveUnknown($context, $session);
            return;
        }

        if (
            !$this->callbackData->matchesDraftSession($callback, $session, $update)
            || $draft->status !== ExpenseDraftStatus::ACTIVE
        ) {
            $this->answerStaleCallback($update, $context, $session);
            return;
        }

        if ($callback['action'] === CallbackActions::EXPENSE_SHOW_CARD_ACTION) {
            $this->telegramClient->answerCallbackQuery($callbackQueryId);
            $this->draftCard->reanchor($context, $session);
            return;
        }

        $step = $this->stepRouter->resolve($session);
        if ($step !== null) {
            $updatedSession = $step->handle($update, $context, $session);
            if ($updatedSession->draft->status !== ExpenseDraftStatus::DISCARDED) {
                $this->saveSession($context, $updatedSession);
            }
            return;
        }

        $this->answerStaleCallback($update, $context, $session);
    }

    private function requireSession(?ExpenseDraftSession $session): ExpenseDraftSession
    {
        return $session ?? throw new \LogicException('Expected an expense draft session.');
    }

    private function answerStaleCallback(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?ExpenseDraftSession $draftSession,
    ): void {
        if ($update->callbackQueryId !== null) {
            $this->telegramClient->answerCallbackQuery(
                $update->callbackQueryId,
                $this->screen->trans('expense.add.callback.stale', $context),
            );
        }

        if ($draftSession !== null && !$draftSession->draft->isExpired()) {
            if ($draftSession->draft->status === ExpenseDraftStatus::ACTIVE) {
                $this->draftCard->reanchor($context, $draftSession);
                return;
            }

            if ($draftSession->draft->status === ExpenseDraftStatus::PAUSED) {
                return;
            }
        }

        $this->screen->showExpired($context, $update->callbackMessageId, null, null);
    }

    private function saveSession(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): void
    {
        $this->draftService->saveDraft(
            $session->draft,
            $context->user->getId(),
            $context->activeFamily->getId(),
        );
        $session->interaction->synchronizeWithDraft($session->draft->updatedAt);
        $this->interactionStateRepository->saveInteractionState(
            $session->draft,
            $session->interaction,
        );
    }

    private function reconcileSaveState(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): void
    {
        $status = $this->draftService->getSaveAttemptStatus(
            $session->draft,
            $context->user->getId(),
            $context->activeFamily->getId(),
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
            $this->screen->renderReviewSummary($context, $session, $session->interaction->cardMessageId);
        }
        $this->saveSession($context, $session);
    }

    private function entryIntent(?string $text, TelegramUserContext $context): ?ExpenseEntryIntent
    {
        if ($text === $this->screen->trans('main_menu.continue_expense', $context)) {
            return ExpenseEntryIntent::CONTINUE;
        }

        if ($text === '/add' || $text === $this->screen->trans('main_menu.add_expense', $context)) {
            return ExpenseEntryIntent::ADD;
        }

        return null;
    }

}
