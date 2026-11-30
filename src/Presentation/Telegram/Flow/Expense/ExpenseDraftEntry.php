<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Expense\Application\ExpenseDraftService;
use App\Expense\Application\Draft\ExpenseDraft;
use App\Expense\Application\Draft\ExpenseDraftStatus;
use App\Expense\Domain\ValueObject\ExpenseSaveAttemptStatus;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use DateTimeImmutable;

final readonly class ExpenseDraftEntry
{
    public function __construct(
        private ExpenseDraftService $draftService,
        private ExpenseDraftInteractionStateRepositoryInterface $interactionStateRepository,
        private ExpenseDraftScreen $screen,
        private ExpenseDraftCard $draftCard,
        private ExpenseSaveScreen $saveScreen,
    ) {}

    public function startOrResume(TelegramFamilyMemberContext $context, ExpenseEntryIntent $intent): void
    {
        $this->handleEntry($context, $intent, $this->findDraft($context));
    }

    public function findDraft(TelegramFamilyMemberContext $context): ?ExpenseDraftSession
    {
        $userId = $context->user->getId();
        $activeFamilyId = $context->activeFamily->getId();
        $draft = $this->draftService->findDraft($userId, $activeFamilyId);
        if ($draft === null) {
            return null;
        }

        $interaction = $this->interactionStateRepository->findInteractionState($userId, $activeFamilyId);
        if (
            $interaction !== null
            && (
                $interaction->telegramUserId !== $context->telegramUserId
                || $interaction->chatId !== $context->chatId
            )
        ) {
            $this->draftService->removeDraft($userId, $activeFamilyId, $draft->persistenceRevision);
            return null;
        }

        if (
            $interaction === null
            || $interaction->currentStep === ExpenseDraftStep::INITIAL
            || $interaction->currentStep === ExpenseDraftStep::UNKNOWN
            || !$interaction->isSynchronizedWithDraft($draft->updatedAt)
        ) {
            $interactionRevision = $interaction?->persistenceRevision;
            $interaction = $this->recoverInteractionState($context, $draft);
            $interaction->persistenceRevision = $interactionRevision;
            $this->interactionStateRepository->saveInteractionState($draft, $interaction);
        }

        return new ExpenseDraftSession($draft, $interaction);
    }

    public function startDraft(TelegramFamilyMemberContext $context, ?int $messageId = null): void
    {
        $draft = $this->draftService->createDraft(
            $context->user->getId(),
            $context->activeFamily->getId(),
            new DateTimeImmutable('today', $context->activeFamily->getTimezone()->toDateTimeZone()),
        );
        $session = new ExpenseDraftSession(
            $draft,
            ExpenseDraftInteractionState::createNew(
                $context->telegramUserId,
                $context->chatId,
                ExpenseDraftStep::STORE,
            ),
        );
        $session->interaction->persistenceRevision = $this->interactionStateRepository
            ->findInteractionState($context->user->getId(), $context->activeFamily->getId())
            ?->persistenceRevision;
        $this->interactionStateRepository->saveInteractionState(
            $session->draft,
            $session->interaction,
        );
        $this->draftCard->render($context, $session, $messageId);
    }

    private function handleEntry(
        TelegramFamilyMemberContext $context,
        ExpenseEntryIntent $intent,
        ?ExpenseDraftSession $session,
    ): void {
        $draft = $session?->draft;
        if ($draft !== null && $draft->isExpired()) {
            $this->draftService->removeDraft(
                $context->user->getId(),
                $context->activeFamily->getId(),
                $draft->persistenceRevision,
            );
            $draft = null;

            if ($intent === ExpenseEntryIntent::CONTINUE) {
                $this->screen->showExpired($context, null, null, null);
                return;
            }
        }

        if ($intent === ExpenseEntryIntent::CONTINUE && $draft !== null && $draft->status->isTerminal()) {
            if ($draft->status === ExpenseDraftStatus::SAVED && $this->isCommitted($context, $session)) {
                $session->interaction->setCardMessage($this->saveScreen->renderSuccess($context, $session));
                $this->persistSession($context, $session);
                return;
            }
            $this->screen->showExpired($context, null, null, null, 'expense.add.callback.stale');
            return;
        }

        if ($draft !== null && in_array($draft->status, [ExpenseDraftStatus::SAVING, ExpenseDraftStatus::SAVE_UNKNOWN], true)) {
            $this->reconcileSaveStatus($context, $session);
            return;
        }

        if ($draft !== null && in_array($draft->status, [ExpenseDraftStatus::ACTIVE, ExpenseDraftStatus::PAUSED], true)) {
            if ($draft->status === ExpenseDraftStatus::PAUSED) {
                $this->draftService->resumeDraft(
                    $draft,
                    $context->user->getId(),
                    $context->activeFamily->getId(),
                );
                $session->interaction->synchronizeWithDraft($draft->updatedAt);
                $session->interaction->invalidateCallbacks();
                $this->interactionStateRepository->saveInteractionState(
                    $draft,
                    $session->interaction,
                );
            }
            $this->draftCard->reanchor($context, $session);
            return;
        }

        if ($intent === ExpenseEntryIntent::CONTINUE && $draft === null) {
            $this->screen->showExpired($context, null, null, null);
            return;
        }

        $this->startDraft($context);
    }

    private function recoverInteractionState(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
    ): ExpenseDraftInteractionState {
        $step = match (true) {
            $draft->storeId === null => ExpenseDraftStep::STORE,
            $draft->amount === null || $draft->currency === null => ExpenseDraftStep::AMOUNT,
            $draft->categoryAllocations === [] => ExpenseDraftStep::CATEGORY,
            $draft->status->isDurable() => ExpenseDraftStep::REVIEW,
            default => ExpenseDraftStep::SPLIT,
        };

        $interaction = ExpenseDraftInteractionState::createNew(
            $context->telegramUserId,
            $context->chatId,
            $step,
        );
        $interaction->synchronizeWithDraft($draft->updatedAt);
        $interaction->invalidateCallbacks();

        return $interaction;
    }

    private function reconcileSaveStatus(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): void
    {
        $draft = $session->draft;
        $status = $this->draftService->getSaveAttemptStatus(
            $draft,
            $context->user->getId(),
            $context->activeFamily->getId(),
        );
        if ($status === ExpenseSaveAttemptStatus::COMPLETED) {
            $draft->setStatus(ExpenseDraftStatus::SAVED);
            $session->interaction->setCardMessage($this->saveScreen->renderSuccess($context, $session));
            $this->persistSession($context, $session);
            return;
        }
        if ($status === ExpenseSaveAttemptStatus::PENDING) {
            $draft->setStatus(ExpenseDraftStatus::SAVE_UNKNOWN);
            $session->interaction->setCardMessage($this->saveScreen->showSaveUnknown($context, $session));
            $this->persistSession($context, $session);
            return;
        }

        $draft->setStatus(ExpenseDraftStatus::ACTIVE);
        $session->interaction->setStep(ExpenseDraftStep::REVIEW);
        $this->draftCard->render($context, $session, $session->interaction->cardMessageId);
    }

    private function persistSession(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): void
    {
        $this->draftService->saveDraft($session->draft, $context->user->getId(), $context->activeFamily->getId());
        $session->interaction->synchronizeWithDraft($session->draft->updatedAt);
        $this->interactionStateRepository->saveInteractionState($session->draft, $session->interaction);
    }

    private function isCommitted(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): bool
    {
        return $this->draftService->isSaveAttemptCompleted(
            $session->draft,
            $context->user->getId(),
            $context->activeFamily->getId(),
        );
    }
}
