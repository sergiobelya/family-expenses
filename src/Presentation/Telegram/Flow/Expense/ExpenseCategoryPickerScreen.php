<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Catalog\Application\Query\ListCategoriesQuery;
use App\Catalog\Application\Query\SearchCategoriesQuery;
use App\Catalog\Domain\Entity\Category;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Expense\Domain\ExpenseDraft;
use App\Expense\Domain\ExpenseDraftStep;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;

final readonly class ExpenseCategoryPickerScreen
{
    private const int PAGE_SIZE = 8;

    public function __construct(
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private ExpenseCategoryPickerPresentation $presentation,
        private ExpenseDraftScreen $draftScreen,
    ) {
    }

    public function render(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ?int $messageId,
        ?string $errorKey = null
    ): int {
        if ($this->isSearchStep($draft) && $draft->categoryFlow->searchQuery === null) {
            return $this->renderSearchPrompt($context, $draft, $messageId, $errorKey);
        }

        $categories = $this->categories($context, $draft);
        if ($draft->categoryFlow->searchQuery === null) {
            $categories = $this->sortCategories($categories, $draft);
        }

        $renderedMessageId = $this->isSearchStep($draft)
            ? $this->renderSearchResults($context, $draft, $messageId, $categories, $errorKey)
            : $this->renderList($context, $draft, $messageId, $categories, $errorKey);
        $draft->setCardMessage($renderedMessageId);

        return $renderedMessageId;
    }

    /** @return list<Category> */
    private function categories(TelegramFamilyMemberContext $context, ExpenseDraft $draft): array
    {
        if ($draft->categoryFlow->searchQuery !== null) {
            /** @var list<Category> $categories */
            $categories = $this->messageBusDispatcher->dispatchQuery(new SearchCategoriesQuery(
                $context->activeFamily->getId(),
                $context->user->getId(),
                $draft->categoryFlow->searchQuery
            ));

            return $categories;
        }

        /** @var list<Category> $categories */
        $categories = $this->messageBusDispatcher->dispatchQuery(new ListCategoriesQuery(
            $context->activeFamily->getId(),
            $context->user->getId()
        ));

        return $categories;
    }

    /**
     * @param list<Category> $categories
     * @return list<Category>
     */
    private function sortCategories(array $categories, ExpenseDraft $draft): array
    {
        usort($categories, static function (Category $left, Category $right) use ($draft): int {
            $leftIsDefault = $draft->defaultCategoryId?->equals($left->getId()) ?? false;
            $rightIsDefault = $draft->defaultCategoryId?->equals($right->getId()) ?? false;
            if ($leftIsDefault !== $rightIsDefault) {
                return $leftIsDefault ? -1 : 1;
            }

            return strcasecmp((string) $left->getName(), (string) $right->getName())
                ?: strcmp($left->getId()->toRfc4122(), $right->getId()->toRfc4122());
        });

        return $categories;
    }

    /** @param list<Category> $categories */
    private function renderList(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ?int $messageId,
        array $categories,
        ?string $errorKey
    ): int {
        $page = $this->validPage($draft, count($categories));
        return $this->draftScreen->renderFlowStep(
            $context,
            $draft,
            $messageId,
            $this->presentation->listPrompt($context, $draft, $categories),
            $this->presentation->listButtons($context, $draft, $categories, $page),
            $errorKey
        );
    }

    /** @param list<Category> $categories */
    private function renderSearchResults(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ?int $messageId,
        array $categories,
        ?string $errorKey
    ): int {
        $page = $this->validPage($draft, count($categories));
        return $this->draftScreen->renderFlowStep(
            $context,
            $draft,
            $messageId,
            $this->presentation->searchResultPrompt($context, $draft, $categories),
            $this->presentation->searchButtons($context, $draft, $categories, $page),
            $errorKey
        );
    }

    private function renderSearchPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ?int $messageId,
        ?string $errorKey
    ): int {
        return $this->draftScreen->renderFlowStep(
            $context,
            $draft,
            $messageId,
            $this->presentation->searchPrompt($context),
            $this->presentation->searchPromptButtons($context, $draft),
            $errorKey
        );
    }


    private function validPage(ExpenseDraft $draft, int $count): int
    {
        return min($draft->categoryFlow->page, max(0, (int) ceil($count / self::PAGE_SIZE) - 1));
    }

    private function isSearchStep(ExpenseDraft $draft): bool
    {
        return in_array($draft->currentStep, [ExpenseDraftStep::CATEGORY_SEARCH, ExpenseDraftStep::SPLIT_SEARCH], true);
    }
}
