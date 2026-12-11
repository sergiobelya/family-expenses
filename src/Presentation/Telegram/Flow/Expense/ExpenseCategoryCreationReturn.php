<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Catalog\Application\Query\ListCategoriesQuery;
use App\Catalog\Domain\Entity\Category;
use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\Draft\ExpenseDraftStatus;
use App\Expense\Application\ExpenseDraftService;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseCategoryCreationReturn
{
    public function __construct(
        private ExpenseDraftService $draftService,
        private ExpenseDraftInteractionStateRepositoryInterface $interactionStateRepository,
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private ExpenseDraftCard $draftCard,
        private ExpenseDraftScreen $draftScreen,
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
    ) {}

    public function handle(
        TelegramFamilyMemberContext $context,
        ?ExpenseCategoryCreationReturnContext $returnContext,
        ?string $categoryIdValue,
    ): void {
        if ($returnContext === null || !$returnContext->matches($context)) {
            $this->showStaleMessage($context);
            return;
        }

        $draft = $this->findPausedDraft($context, $returnContext);
        if ($draft === null) {
            $this->showStaleMessage($context);
            return;
        }
        $this->returnToDraft($context, $draft, $categoryIdValue);
    }

    private function returnToDraft(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?string $categoryIdValue,
    ): void {
        if ($draftSession->draft->isExpired()) {
            $this->draftService->removeDraft(
                $context->user->getId(),
                $context->activeFamily->familyId,
                $draftSession->draft->persistenceRevision,
            );
            $this->draftScreen->showExpired($context, null, null, null);
            return;
        }
        if ($categoryIdValue === null || !Uuid::isValid($categoryIdValue)) {
            $this->showStaleMessage($context);
            return;
        }

        $category = $this->findCategory($context, CategoryId::fromString($categoryIdValue));
        if ($category === null) {
            $this->resumePicker($context, $draftSession);
            return;
        }

        $this->draftService->resumeDraft(
            $draftSession->draft,
            $context->user->getId(),
            $context->activeFamily->familyId,
        );
        $draftSession->interaction->synchronizeWithDraft($draftSession->draft->updatedAt);
        $this->interactionStateRepository->saveInteractionState(
            $draftSession->draft,
            $draftSession->interaction,
        );
        $this->continueWithCategory($context, $draftSession, $category);
    }

    private function continueWithCategory(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        Category $category,
    ): void {
        if ($draftSession->interaction->currentStep === ExpenseDraftStep::CATEGORY) {
            $this->selectSingleCategory($context, $draftSession, $category);
            return;
        }
        $draftSession->interaction->setCategoryFlowState(null, 0, $category->getId(), count($draftSession->draft->categoryAllocations));
        $draftSession->interaction->setStep(ExpenseDraftStep::SPLIT_AMOUNT, 'split_amount', 'split_new');
        $this->draftCard->render($context, $draftSession, $draftSession->interaction->cardMessageId);
    }

    private function findPausedDraft(
        TelegramFamilyMemberContext $context,
        ExpenseCategoryCreationReturnContext $returnContext,
    ): ?ExpenseDraftSession {
        $draft = $this->draftService->findDraft(
            $context->user->getId(),
            $context->activeFamily->familyId,
        );
        $interaction = $this->interactionStateRepository->findInteractionState(
            $context->user->getId(),
            $context->activeFamily->familyId,
        );
        if (
            $draft === null
            || $interaction === null
            || $draft->status !== ExpenseDraftStatus::PAUSED
            || !$interaction->isSynchronizedWithDraft($draft->updatedAt)
        ) {
            return null;
        }

        if (
            $interaction->telegramUserId !== $context->telegramUserId
            || $interaction->chatId !== $context->chatId
            || $interaction->currentStep !== $returnContext->returnStep
            || $interaction->returnStep !== $returnContext->returnMarker()
            || !hash_equals($draft->idempotencyKey, $returnContext->draftToken)
        ) {
            return null;
        }

        return new ExpenseDraftSession($draft, $interaction);
    }

    private function findCategory(
        TelegramFamilyMemberContext $context,
        CategoryId $categoryId,
    ): ?Category {
        /** @var list<Category> $categories */
        $categories = $this->messageBusDispatcher->dispatchQuery(new ListCategoriesQuery(
            $context->activeFamily->familyId,
            $context->user->getId(),
        ));
        foreach ($categories as $category) {
            if ($category->getId()->equals($categoryId)) {
                return $category;
            }
        }

        return null;
    }

    private function selectSingleCategory(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        Category $category,
    ): void {
        if ($draftSession->draft->amount === null) {
            $this->resumePicker($context, $draftSession);
            return;
        }
        $draftSession->draft->setCategoryAllocations([
            new ExpenseAllocationData($category->getId(), $draftSession->draft->amount),
        ]);
        $draftSession->interaction->setCategoryFlowState(null, 0);
        $draftSession->interaction->setStep(ExpenseDraftStep::REVIEW);
        $this->draftCard->render($context, $draftSession, $draftSession->interaction->cardMessageId);
    }

    private function resumePicker(TelegramFamilyMemberContext $context, ExpenseDraftSession $draftSession): void
    {
        $this->draftService->resumeDraft(
            $draftSession->draft,
            $context->user->getId(),
            $context->activeFamily->familyId,
        );
        $draftSession->interaction->setCategoryFlowState(null, 0);
        $draftSession->interaction->setStep($draftSession->interaction->returnStep === 'split_category_creation'
            ? ExpenseDraftStep::SPLIT_PICK_CATEGORY
            : ExpenseDraftStep::CATEGORY);
        $this->draftCard->render(
            $context,
            $draftSession,
            $draftSession->interaction->cardMessageId,
            'expense.add.category.unavailable_generic',
        );
    }

    private function showStaleMessage(TelegramFamilyMemberContext $context): void
    {
        $this->telegramClient->sendMessage(
            $context->chatId,
            $this->translator->trans('expense.add.callback.stale', [], null, $context->language),
        );
    }
}
