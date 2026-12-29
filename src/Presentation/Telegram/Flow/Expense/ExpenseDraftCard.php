<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Expense\Application\ExpenseDraftService;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use LogicException;

final readonly class ExpenseDraftCard
{
    public function __construct(
        private ExpenseDraftScreen $screen,
        private AddExpenseStepRouter $stepRouter,
        private ExpenseDraftService $draftService,
        private ExpenseDraftInteractionStateRepositoryInterface $interactionStateRepository,
        private ExpenseSaveScreen $saveScreen,
    ) {}

    public function reanchor(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?int $updateId = null,
    ): void {
        $previousMessageId = $draftSession->interaction->cardMessageId;
        $newMessageId = $this->render($context, $draftSession, null, updateId: $updateId);

        if ($previousMessageId !== null && $previousMessageId !== $newMessageId) {
            $this->screen->closeMovedCard($context->chatId, $previousMessageId);
        }
    }

    public function render(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?int $messageId,
        ?string $errorKey = null,
        ?int $updateId = null,
    ): int {
        $step = $this->stepRouter->resolve($draftSession);
        if ($draftSession->interaction->currentStep === ExpenseDraftStep::REVIEW) {
            $renderedMessageId = $this->screen->renderReviewSummary(
                $context,
                $draftSession,
                $messageId,
                updateId: $updateId,
            );
        } elseif ($step !== null) {
            $renderedMessageId = $step->render($context, $draftSession, $messageId, $errorKey);
        } elseif ($draftSession->interaction->currentStep === ExpenseDraftStep::STORE) {
            $renderedMessageId = $this->screen->renderDraft($context, $draftSession, $messageId, $errorKey);
        } elseif ($draftSession->interaction->currentStep === ExpenseDraftStep::AMOUNT) {
            $renderedMessageId = $this->screen->renderAmountPrompt($context, $draftSession, $messageId, $errorKey);
        } elseif ($draftSession->interaction->currentStep === ExpenseDraftStep::CATEGORY) {
            $renderedMessageId = $this->screen->renderCategoryPrompt($context, $draftSession, $messageId, $errorKey);
        } else {
            throw new LogicException('No renderer is registered for the current expense draft step.');
        }

        $draftSession->interaction->setCardMessage($renderedMessageId);
        $this->draftService->saveDraft($draftSession->draft, $context->user->getId(), $context->activeFamily->familyId);
        $draftSession->interaction->synchronizeWithDraft($draftSession->draft->updatedAt);
        $this->interactionStateRepository->saveInteractionState(
            $draftSession->draft,
            $draftSession->interaction,
        );

        return $renderedMessageId;
    }

    public function showSaveUnknown(TelegramFamilyMemberContext $context, ExpenseDraftSession $draftSession): void
    {
        $messageId = $this->saveScreen->showSaveUnknown($context, $draftSession);
        if ($draftSession->interaction->cardMessageId !== $messageId) {
            $draftSession->interaction->setCardMessage($messageId);
            $this->interactionStateRepository->saveInteractionState(
                $draftSession->draft,
                $draftSession->interaction,
            );
        }
    }

}
