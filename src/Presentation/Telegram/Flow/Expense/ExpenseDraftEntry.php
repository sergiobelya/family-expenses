<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Catalog\Application\Query\GetStoreQuery;
use App\Catalog\Domain\Entity\Store;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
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
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private ExpenseDraftInteractionStateRepositoryInterface $interactionStateRepository,
        private ExpenseDraftScreen $screen,
        private ExpenseDraftCard $draftCard,
        private ExpenseSaveScreen $saveScreen,
        private ExpenseDraftReplyKeyboardUpdater $replyKeyboardUpdater,
    ) {}

    public function startOrResume(TelegramFamilyMemberContext $context, ExpenseEntryIntent $intent): void
    {
        $this->handleEntry($context, $intent, $this->findDraft($context));
    }

    public function findDraft(TelegramFamilyMemberContext $context): ?ExpenseDraftSession
    {
        $userId = $context->user->getId();
        $activeFamilyId = $context->activeFamily->familyId;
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

    public function startDraft(
        TelegramFamilyMemberContext $context,
        ?int $messageId = null,
        bool $notifyAboutStart = false,
    ): void {
        $draft = $this->draftService->createDraft(
            $context->user->getId(),
            $context->activeFamily->familyId,
            new DateTimeImmutable('today', new \DateTimeZone($context->activeFamily->timezone)),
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
            ->findInteractionState($context->user->getId(), $context->activeFamily->familyId)
            ?->persistenceRevision;
        $this->interactionStateRepository->saveInteractionState(
            $session->draft,
            $session->interaction,
        );
        $this->draftCard->render($context, $session, $messageId);
        if ($notifyAboutStart) {
            $this->replyKeyboardUpdater->update($context, true);
        } else {
            $this->replyKeyboardUpdater->refreshWithoutNotice($context, true);
        }
    }

    private function handleEntry(
        TelegramFamilyMemberContext $context,
        ExpenseEntryIntent $intent,
        ?ExpenseDraftSession $session,
    ): void {
        if ($session === null) {
            $this->handleMissingSession($context, $intent);
            return;
        }

        if ($session->draft->isExpired()) {
            $this->handleExpiredSession($context, $intent, $session);
            return;
        }

        $this->handleExistingSession($context, $intent, $session);
    }

    private function handleMissingSession(
        TelegramFamilyMemberContext $context,
        ExpenseEntryIntent $intent,
        bool $notifyAboutStart = false,
    ): void {
        if ($intent === ExpenseEntryIntent::CONTINUE) {
            $this->screen->showExpired($context, null, null, null);
            $this->replyKeyboardUpdater->update($context, false);
            return;
        }

        $this->startDraft($context, notifyAboutStart: $notifyAboutStart);
    }

    private function handleExpiredSession(
        TelegramFamilyMemberContext $context,
        ExpenseEntryIntent $intent,
        ExpenseDraftSession $session,
    ): void {
        $this->draftService->removeDraft(
            $context->user->getId(),
            $context->activeFamily->familyId,
            $session->draft->persistenceRevision,
        );
        $this->handleMissingSession(
            $context,
            $intent,
            notifyAboutStart: $session->draft->status !== ExpenseDraftStatus::SAVED,
        );
    }

    private function handleExistingSession(
        TelegramFamilyMemberContext $context,
        ExpenseEntryIntent $intent,
        ExpenseDraftSession $session,
    ): void {
        $draft = $session->draft;
        if ($intent === ExpenseEntryIntent::CONTINUE && $draft->status->isTerminal()) {
            $this->handleTerminalDraft($context, $session);
            return;
        }

        if (in_array($draft->status, [ExpenseDraftStatus::SAVING, ExpenseDraftStatus::SAVE_UNKNOWN], true)) {
            $this->reconcileSaveStatus($context, $session);
            return;
        }

        if (in_array($draft->status, [ExpenseDraftStatus::ACTIVE, ExpenseDraftStatus::PAUSED], true)) {
            $this->resumeSession($context, $session);
            return;
        }

        $this->handleMissingSession($context, $intent);
    }

    private function handleTerminalDraft(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
    ): void {
        if ($session->draft->status === ExpenseDraftStatus::SAVED && $this->isCommitted($context, $session)) {
            $session->interaction->setCardMessage($this->saveScreen->renderSuccess($context, $session));
            $this->persistSession($context, $session);
            $this->replyKeyboardUpdater->refreshWithoutNotice($context, false);
            return;
        }

        $this->screen->showExpired($context, null, null, null, 'expense.add.callback.stale');
    }

    private function resumeSession(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): void
    {
        $createdStoreId = $session->interaction->pendingCreatedStoreId;
        if ($createdStoreId !== null) {
            if ($session->interaction->currentStep === ExpenseDraftStep::STORE) {
                /** @var Store|null $store */
                $store = $this->messageBusDispatcher->dispatchQuery(new GetStoreQuery(
                    $context->activeFamily->familyId,
                    $context->user->getId(),
                    $createdStoreId,
                ));

                if ($store !== null) {
                    $session->draft->setStore(
                        $store->getId(),
                        $store->getDefaultCategoryId(),
                    );
                    $session->interaction->setStep(ExpenseDraftStep::AMOUNT, 'amount');
                }
            }
            $session->interaction->clearPendingCreatedStore();
        }

        if ($session->draft->status === ExpenseDraftStatus::PAUSED) {
            $this->draftService->resumeDraft(
                $session->draft,
                $context->user->getId(),
                $context->activeFamily->familyId,
            );
            $session->interaction->synchronizeWithDraft($session->draft->updatedAt);
            $session->interaction->invalidateCallbacks();
            $this->interactionStateRepository->saveInteractionState($session->draft, $session->interaction);
        }

        $this->draftCard->reanchor($context, $session);
        $this->replyKeyboardUpdater->refreshWithoutNotice($context, true);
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
            $context->activeFamily->familyId,
        );
        if ($status === ExpenseSaveAttemptStatus::COMPLETED) {
            $draft->setStatus(ExpenseDraftStatus::SAVED);
            $session->interaction->setCardMessage($this->saveScreen->renderSuccess($context, $session));
            $this->persistSession($context, $session);
            $this->replyKeyboardUpdater->refreshWithoutNotice($context, false);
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
        $this->draftService->saveDraft($session->draft, $context->user->getId(), $context->activeFamily->familyId);
        $session->interaction->synchronizeWithDraft($session->draft->updatedAt);
        $this->interactionStateRepository->saveInteractionState($session->draft, $session->interaction);
    }

    private function isCommitted(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): bool
    {
        return $this->draftService->isSaveAttemptCompleted(
            $session->draft,
            $context->user->getId(),
            $context->activeFamily->familyId,
        );
    }
}
