<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Catalog\Application\Query\ListCategoriesQuery;
use App\Catalog\Domain\Entity\Category;
use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\ExpenseDraftService;
use App\Expense\Domain\ExpenseDraft;
use App\Expense\Domain\ExpenseDraftAllocation;
use App\Expense\Domain\ExpenseDraftStep;
use App\Expense\Domain\ExpenseDraftStatus;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseCategoryCreationReturn
{
    public function __construct(
        private ExpenseDraftService $draftService,
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private ExpenseDraftCard $draftCard,
        private ExpenseDraftScreen $draftScreen,
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
    ) {
    }

    public function handle(
        TelegramFamilyMemberContext $context,
        ?ExpenseCategoryCreationReturnContext $returnContext,
        ?string $categoryIdValue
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
        ExpenseDraft $draft,
        ?string $categoryIdValue
    ): void {
        if ($draft->isExpired()) {
            $this->draftService->removeDraft($context->user->getId(), $context->activeFamily->getId());
            $this->draftScreen->showExpired($context, null, null, null);
            return;
        }
        if ($categoryIdValue === null || !Uuid::isValid($categoryIdValue)) {
            $this->showStaleMessage($context);
            return;
        }

        $category = $this->findCategory($context, CategoryId::fromString($categoryIdValue));
        if ($category === null) {
            $this->resumePicker($context, $draft);
            return;
        }

        $this->draftService->resumeDraft($draft, $context->user->getId());
        $this->continueWithCategory($context, $draft, $category);
    }

    private function continueWithCategory(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        Category $category
    ): void {
        if ($draft->currentStep === ExpenseDraftStep::CATEGORY) {
            $this->selectSingleCategory($context, $draft, $category);
            return;
        }
        $draft->setCategoryFlowState(null, 0, $category->getId(), count($draft->categoryAllocations));
        $draft->setStep(ExpenseDraftStep::SPLIT_AMOUNT, 'split_amount', 'split_new');
        $this->draftCard->render($context, $draft, $draft->cardMessageId);
    }

    private function findPausedDraft(
        TelegramFamilyMemberContext $context,
        ExpenseCategoryCreationReturnContext $returnContext
    ): ?ExpenseDraft {
        $draft = $this->draftService->findDraft(
            $context->user->getId(),
            $context->activeFamily->getId(),
            $context->telegramUserId,
            $context->chatId
        );
        if (
            $draft === null
            || $draft->status !== ExpenseDraftStatus::PAUSED
            || $draft->currentStep !== $returnContext->returnStep
            || $draft->returnStep !== $returnContext->returnMarker()
            || !hash_equals($draft->idempotencyKey, $returnContext->draftToken)
        ) {
            return null;
        }

        return $draft;
    }

    private function findCategory(
        TelegramFamilyMemberContext $context,
        CategoryId $categoryId
    ): ?Category {
        /** @var list<Category> $categories */
        $categories = $this->messageBusDispatcher->dispatchQuery(new ListCategoriesQuery(
            $context->activeFamily->getId(),
            $context->user->getId()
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
        ExpenseDraft $draft,
        Category $category
    ): void {
        if ($draft->amount === null) {
            $this->resumePicker($context, $draft);
            return;
        }
        $draft->setCategoryAllocations([
            new ExpenseDraftAllocation($category->getId(), $draft->amount),
        ]);
        $draft->setCategoryFlowState(null, 0);
        $draft->setStep(ExpenseDraftStep::REVIEW);
        $this->draftCard->render($context, $draft, $draft->cardMessageId);
    }

    private function resumePicker(TelegramFamilyMemberContext $context, ExpenseDraft $draft): void
    {
        $this->draftService->resumeDraft($draft, $context->user->getId());
        $draft->setCategoryFlowState(null, 0);
        $draft->setStep($draft->returnStep === 'split_category_creation'
            ? ExpenseDraftStep::SPLIT_PICK_CATEGORY
            : ExpenseDraftStep::CATEGORY);
        $this->draftCard->render($context, $draft, $draft->cardMessageId, 'expense.add.category.unavailable_generic');
    }

    private function showStaleMessage(TelegramFamilyMemberContext $context): void
    {
        $this->telegramClient->sendMessage(
            $context->chatId,
            $this->translator->trans('expense.add.callback.stale', [], null, $context->language)
        );
    }
}
