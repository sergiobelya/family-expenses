<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Expense\Application\Command\FailExpenseSaveAttemptCommand;
use App\Expense\Application\Draft\ExpenseDraftStatus;
use App\Expense\Application\ExpenseDraftService;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class ExpenseDraftCancelAction
{
    public function __construct(
        private ExpenseSaveScreen $saveScreen,
        private ExpenseDraftCard $draftCard,
        private ExpenseDraftService $draftService,
        private MessageBusDispatcherInterface $messageBus,
        private LoggerInterface $logger,
    ) {}

    public function handle(
        int $updateId,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        string $action,
    ): void {
        if ($action === CallbackActions::EXPENSE_CANCEL_NO) {
            $this->keepEditing($updateId, $context, $session);
            return;
        }

        if ($action !== CallbackActions::EXPENSE_CANCEL_YES) {
            $this->saveScreen->renderCancelConfirmation($context, $session);
            return;
        }

        $this->confirmDiscard($context, $session);
    }

    public function request(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
    ): void {
        if ($session->draft->status === ExpenseDraftStatus::ACTIVE) {
            if ($session->draft->storeId === null) {
                $this->discard($context, $session);
                return;
            }
            $session->interaction->beginCancel();
            $this->saveScreen->renderCancelConfirmation($context, $session);
            return;
        }

        if ($session->draft->status !== ExpenseDraftStatus::SAVE_UNKNOWN) {
            $this->discard($context, $session);
            return;
        }

        $committed = $this->checkCommitted($context, $session);
        if ($committed === null) {
            $this->saveScreen->showSaveUnknown($context, $session);
        } elseif ($committed) {
            $this->showCommitted($context, $session);
        } else {
            $session->interaction->beginCancel();
            $this->saveScreen->renderCancelConfirmation($context, $session);
        }
    }

    private function keepEditing(
        int $updateId,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
    ): void {
        if (!$session->interaction->keepEditing()) {
            $session->interaction->setStep(ExpenseDraftStep::REVIEW);
        }
        if ($session->draft->status === ExpenseDraftStatus::SAVE_UNKNOWN) {
            $session->interaction->setCardMessage($this->saveScreen->showSaveUnknown($context, $session));
            return;
        }
        $this->draftCard->reanchor($context, $session, $updateId);
    }

    private function confirmDiscard(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
    ): void {
        if ($session->draft->status === ExpenseDraftStatus::ACTIVE) {
            $this->discard($context, $session);
            return;
        }

        $committed = $this->checkCommitted($context, $session);
        if ($committed === null) {
            $this->saveScreen->showSaveUnknown($context, $session);
        } elseif ($committed) {
            $this->showCommitted($context, $session);
        } elseif ($this->failSaveAttempt($context, $session)) {
            $this->discard($context, $session);
        }
    }

    private function failSaveAttempt(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
    ): bool {
        try {
            $this->messageBus->dispatchCommand(new FailExpenseSaveAttemptCommand(
                $context->user->getId(),
                $context->activeFamily->familyId,
                $session->draft->idempotencyKey,
            ));
            return true;
        } catch (Throwable) {
            $this->logUnknownOutcome($context, $session);
            $this->saveScreen->showSaveUnknown($context, $session);
            return false;
        }
    }

    private function discard(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
    ): void {
        $this->draftService->removeDraft(
            $context->user->getId(),
            $context->activeFamily->familyId,
            $session->draft->persistenceRevision,
        );
        $session->draft->setStatus(ExpenseDraftStatus::DISCARDED);
        $session->interaction->setCardMessage($this->saveScreen->showCancelDone($context, $session));
    }

    private function showCommitted(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
    ): void {
        $session->draft->setStatus(ExpenseDraftStatus::SAVED);
        $session->interaction->setCardMessage($this->saveScreen->renderSuccess($context, $session));
    }

    private function checkCommitted(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
    ): ?bool {
        try {
            return $this->draftService->isSaveAttemptCompleted(
                $session->draft,
                $context->user->getId(),
                $context->activeFamily->familyId,
            );
        } catch (Throwable) {
            $this->logUnknownOutcome($context, $session);
            return null;
        }
    }

    private function logUnknownOutcome(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        ?Throwable $exception = null,
    ): void {
        $logContext = [
            'user_id' => $context->user->getId()->toRfc4122(),
            'family_id' => $context->activeFamily->familyId->toRfc4122(),
            'idempotency_key_hash' => hash('sha256', $session->draft->idempotencyKey),
        ];
        if ($exception !== null) {
            $logContext['exception'] = $exception;
        }
        $this->logger->error('Expense save outcome is unknown.', $logContext);
    }
}
