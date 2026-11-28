<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Infrastructure\Persistence\Redis\UserInteractionStateRepository;
use App\Expense\Application\ExpenseDraftService;
use App\Expense\Domain\ExpenseDraft;
use App\Expense\Domain\ExpenseDraftStep;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Flow\Catalog\CategoryEntryScreen;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseCategoryCreationHandoff implements ExpenseCategoryCreationInterface
{
    public function __construct(
        private ExpenseDraftService $draftService,
        private UserInteractionStateRepository $stateRepository,
        private CategoryEntryScreen $categoryEntryScreen,
        private TranslatorInterface $translator,
    ) {
    }

    public function start(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ?string $prefillName = null
    ): void {
        $returnStep = in_array($draft->currentStep, [ExpenseDraftStep::SPLIT_PICK_CATEGORY, ExpenseDraftStep::SPLIT_SEARCH], true)
            ? ExpenseDraftStep::SPLIT_PICK_CATEGORY
            : ExpenseDraftStep::CATEGORY;
        $returnMarker = $returnStep === ExpenseDraftStep::CATEGORY ? 'category_creation' : 'split_category_creation';
        $draft->setStep($returnStep, null, $returnMarker);
        $this->draftService->pauseDraft($draft, $context->user->getId());
        $returnContext = $this->returnContext($context, $draft, $returnStep);
        $this->stateRepository->clear($context->telegramUserId);
        $this->categoryEntryScreen->startExpenseReturnNameInput($context, $prefillName, $returnContext);
    }

    private function returnContext(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ExpenseDraftStep $returnStep
    ): ExpenseCategoryCreationReturnContext {
        return new ExpenseCategoryCreationReturnContext(
            $draft->userId,
            $draft->familyId,
            $draft->telegramUserId,
            $draft->chatId,
            $draft->idempotencyKey,
            $returnStep,
            $this->pauseMessage($context, $draft),
        );
    }

    private function pauseMessage(TelegramFamilyMemberContext $context, ExpenseDraft $draft): string
    {
        return $this->translator->trans('expense.add.draft.paused_for_creation', [
            '%{expires_at}' => $draft->expiresAt->format('Y-m-d H:i T'),
            '%{entity_name}' => $this->translator->trans('expense.add.category.entity_name', [], null, $context->language),
            '%{section_name}' => $this->translator->trans('expense.add.category.section_name', [], null, $context->language),
        ], null, $context->language);
    }
}
