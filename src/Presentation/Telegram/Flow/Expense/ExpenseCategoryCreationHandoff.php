<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Presentation\Telegram\Interaction\UserInteractionStateRepositoryInterface;
use App\Expense\Application\ExpenseDraftService;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Flow\Catalog\CategoryEntryScreen;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseCategoryCreationHandoff implements ExpenseCategoryCreationInterface
{
    public function __construct(
        private ExpenseDraftService $draftService,
        private ExpenseDraftInteractionStateRepositoryInterface $interactionStateRepository,
        private UserInteractionStateRepositoryInterface $stateRepository,
        private CategoryEntryScreen $categoryEntryScreen,
        private TranslatorInterface $translator,
    ) {}

    #[\Override]
    public function start(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?string $prefillName = null,
    ): void {
        $returnStep = in_array($draftSession->interaction->currentStep, [ExpenseDraftStep::SPLIT_PICK_CATEGORY, ExpenseDraftStep::SPLIT_SEARCH], true)
            ? ExpenseDraftStep::SPLIT_PICK_CATEGORY
            : ExpenseDraftStep::CATEGORY;
        $returnMarker = $returnStep === ExpenseDraftStep::CATEGORY ? 'category_creation' : 'split_category_creation';
        $draftSession->interaction->setStep($returnStep, null, $returnMarker);
        $this->draftService->pauseDraft(
            $draftSession->draft,
            $context->user->getId(),
            $context->activeFamily->familyId,
        );
        $draftSession->interaction->synchronizeWithDraft($draftSession->draft->updatedAt);
        $this->interactionStateRepository->saveInteractionState(
            $draftSession->draft,
            $draftSession->interaction,
        );
        $returnContext = $this->returnContext($context, $draftSession, $returnStep);
        $this->stateRepository->clear($context->telegramUserId);
        $this->categoryEntryScreen->startExpenseReturnNameInput($context, $prefillName, $returnContext);
    }

    private function returnContext(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ExpenseDraftStep $returnStep,
    ): ExpenseCategoryCreationReturnContext {
        return new ExpenseCategoryCreationReturnContext(
            $draftSession->draft->userId,
            $draftSession->draft->familyId,
            $draftSession->interaction->telegramUserId,
            $draftSession->interaction->chatId,
            $draftSession->draft->idempotencyKey,
            $returnStep,
            $this->pauseMessage($context, $draftSession),
        );
    }

    private function pauseMessage(TelegramFamilyMemberContext $context, ExpenseDraftSession $draftSession): string
    {
        return $this->translator->trans('expense.add.draft.paused_for_creation', [
            '%{expires_at}' => $draftSession->draft->expiresAt->format('Y-m-d H:i T'),
            '%{entity_name}' => $this->translator->trans('expense.add.category.entity_name', [], null, $context->language),
            '%{section_name}' => $this->translator->trans('expense.add.category.section_name', [], null, $context->language),
        ], null, $context->language);
    }
}
