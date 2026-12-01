<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Expense\Application\Draft\ExpenseDraftStatus;
use App\Expense\Application\ExpenseDraftService;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;

final readonly class ExpenseDraftCallbackHandler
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
        private ExpenseDraftCancelAction $cancelAction,
    ) {}

    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?ExpenseDraftSession $session,
    ): void {
        $callbackQueryId = $update->callbackQueryId;
        if ($callbackQueryId === null) {
            return;
        }
        $callback = $this->callbackData->parse($update->callbackData ?? '');
        $session = $this->removeExpiredDraft($context, $session);
        $draft = $session?->draft;

        if ($callback !== null && ($draft === null || $draft->status->isTerminal())) {
            $this->handleTerminalOrExpired($update, $context, $session, $callback);
            return;
        }
        if ($draft === null || $callback === null) {
            $this->answerStaleCallback($update, $context, $session);
            return;
        }

        $session = $this->requireSession($session);
        if ($draft->status === ExpenseDraftStatus::SAVING) {
            $this->answerInProgress($callbackQueryId, $context);
            return;
        }
        if ($draft->status === ExpenseDraftStatus::SAVE_UNKNOWN) {
            $this->handleUnknownSave($update, $context, $session, $callback);
            return;
        }
        if (!$this->callbackData->matchesDraftSession($callback, $session, $update)
            || $draft->status !== ExpenseDraftStatus::ACTIVE) {
            $this->answerStaleCallback($update, $context, $session);
            return;
        }
        if ($callback['action'] === CallbackActions::EXPENSE_SHOW_CARD_ACTION) {
            $this->answerAndReanchor($callbackQueryId, $context, $session);
            return;
        }
        if ($callback['action'] === CallbackActions::EXPENSE_CANCEL) {
            $this->handleCancelCallback($callbackQueryId, $context, $session);
            return;
        }
        $this->handleStepCallback($update, $context, $session);
    }

    private function removeExpiredDraft(
        TelegramFamilyMemberContext $context,
        ?ExpenseDraftSession $session,
    ): ?ExpenseDraftSession {
        if ($session === null || !$session->draft->isExpired()) {
            return $session;
        }
        $this->draftService->removeDraft(
            $context->user->getId(),
            $context->activeFamily->getId(),
            $session->draft->persistenceRevision,
        );
        return null;
    }

    /**
     * @param array{token: string, revision: int, action: string} $callback
     */
    private function handleTerminalOrExpired(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?ExpenseDraftSession $session,
        array $callback,
    ): void {
        $draft = $session?->draft;
        $callbackQueryId = $update->callbackQueryId;
        if ($callbackQueryId === null) {
            return;
        }
        if ($draft?->status === ExpenseDraftStatus::SAVED
            && $callback['action'] === CallbackActions::EXPENSE_ADD_ANOTHER_ACTION
            && $this->callbackData->matchesDraftSession($callback, $this->requireSession($session), $update)) {
            $this->telegramClient->answerCallbackQuery($callbackQueryId);
            $this->draftEntry->startDraft($context);
            return;
        }
        if ($draft?->status === ExpenseDraftStatus::SAVED
            && $callback['action'] === CallbackActions::EXPENSE_OPEN_EXPENSE
            && $this->callbackData->matchesDraftSession($callback, $this->requireSession($session), $update)) {
            $this->telegramClient->answerCallbackQuery($callbackQueryId);
            $this->telegramClient->sendMessage(
                $context->chatId,
                $this->screen->trans('main_menu.feature_coming_soon', $context),
            );
            return;
        }

        $terminalDraft = $draft !== null && $draft->status->isTerminal();
        $messageKey = $terminalDraft ? 'expense.add.callback.stale' : 'expense.add.expired.message';
        if ($callback['action'] === CallbackActions::EXPENSE_EXPIRED_CLOSE_ACTION) {
            $this->telegramClient->answerCallbackQuery($callbackQueryId);
            $this->screen->closeExpiredCard($context, $update->callbackMessageId, $messageKey);
        } elseif ($callback['action'] === CallbackActions::EXPENSE_EXPIRED_RESTART_ACTION) {
            $this->telegramClient->answerCallbackQuery($callbackQueryId);
            $this->draftEntry->startDraft($context, $update->callbackMessageId);
        } else {
            $this->telegramClient->answerCallbackQuery($callbackQueryId);
            $this->screen->showExpired(
                $context,
                $update->callbackMessageId,
                $callback['token'],
                $callback['revision'],
                $messageKey,
            );
        }
    }

    /**
     * @param array{token: string, revision: int, action: string} $callback
     */
    private function handleUnknownSave(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        array $callback,
    ): void {
        $supported = in_array($callback['action'], [
            CallbackActions::EXPENSE_RETRY_ACTION,
            CallbackActions::EXPENSE_REVIEW_DRAFT_ACTION,
            CallbackActions::EXPENSE_CANCEL,
            CallbackActions::EXPENSE_CANCEL_YES,
            CallbackActions::EXPENSE_CANCEL_NO,
        ], true);
        if ($supported && $this->callbackData->matchesDraftSession($callback, $session, $update)) {
            $this->handleStepCallback($update, $context, $session);
            return;
        }
        $this->telegramClient->answerCallbackQuery((string) $update->callbackQueryId);
        $this->draftCard->showSaveUnknown($context, $session);
    }

    private function answerInProgress(
        string $callbackQueryId,
        TelegramFamilyMemberContext $context,
    ): void {
        $this->telegramClient->answerCallbackQuery(
            $callbackQueryId,
            $this->screen->trans('expense.add.save.in_progress', $context),
        );
    }

    private function answerAndReanchor(
        string $callbackQueryId,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
    ): void {
        $this->telegramClient->answerCallbackQuery($callbackQueryId);
        $this->draftCard->reanchor($context, $session);
    }

    private function handleCancelCallback(
        string $callbackQueryId,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
    ): void {
        $this->telegramClient->answerCallbackQuery($callbackQueryId);
        $this->cancelAction->request($context, $session);
        if ($session->draft->status !== ExpenseDraftStatus::DISCARDED) {
            $this->saveSession($context, $session);
        }
    }

    private function handleStepCallback(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
    ): void {
        $step = $this->stepRouter->resolve($session);
        if ($step === null) {
            $this->answerStaleCallback($update, $context, $session);
            return;
        }
        $updatedSession = $step->handle($update, $context, $session);
        if ($updatedSession->draft->status !== ExpenseDraftStatus::DISCARDED) {
            $this->saveSession($context, $updatedSession);
        }
    }

    private function answerStaleCallback(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?ExpenseDraftSession $session,
    ): void {
        if ($update->callbackQueryId !== null) {
            $this->telegramClient->answerCallbackQuery(
                $update->callbackQueryId,
                $this->screen->trans('expense.add.callback.stale', $context),
            );
        }
        if ($session !== null && !$session->draft->isExpired()) {
            if ($session->draft->status === ExpenseDraftStatus::ACTIVE) {
                $this->draftCard->reanchor($context, $session);
                return;
            }
            if ($session->draft->status === ExpenseDraftStatus::PAUSED) {
                return;
            }
        }
        $this->screen->showExpired($context, $update->callbackMessageId, null, null);
    }

    private function saveSession(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
    ): void {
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

    private function requireSession(?ExpenseDraftSession $session): ExpenseDraftSession
    {
        return $session ?? throw new \LogicException('Expected an expense draft session.');
    }
}
