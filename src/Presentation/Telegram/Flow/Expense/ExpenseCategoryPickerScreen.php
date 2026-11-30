<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Catalog\Application\Query\ListCategoriesQuery;
use App\Catalog\Application\Query\SearchCategoriesQuery;
use App\Catalog\Domain\Entity\Category;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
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
        ExpenseDraftSession $draftSession,
        ?int $messageId,
        ?string $errorKey = null,
        ?string $errorText = null,
    ): int {
        if ($this->isSearchStep($draftSession) && $draftSession->interaction->categoryFlow->searchQuery === null) {
            return $this->renderSearchPrompt($context, $draftSession, $messageId, $errorKey, $errorText);
        }

        $categories = $this->categories($context, $draftSession);
        if ($draftSession->interaction->categoryFlow->searchQuery === null) {
            $categories = $this->sortCategories($categories, $draftSession);
        }

        $renderedMessageId = $this->isSearchStep($draftSession)
            ? $this->renderSearchResults($context, $draftSession, $messageId, $categories, $errorKey, $errorText)
            : $this->renderList($context, $draftSession, $messageId, $categories, $errorKey, $errorText);
        $draftSession->interaction->setCardMessage($renderedMessageId);

        return $renderedMessageId;
    }

    /**
     * @return list<Category>
     */
    private function categories(TelegramFamilyMemberContext $context, ExpenseDraftSession $draftSession): array
    {
        if ($draftSession->interaction->categoryFlow->searchQuery !== null) {
            /** @var list<Category> $categories */
            $categories = $this->messageBusDispatcher->dispatchQuery(new SearchCategoriesQuery(
                $context->activeFamily->getId(),
                $context->user->getId(),
                $draftSession->interaction->categoryFlow->searchQuery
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
    private function sortCategories(array $categories, ExpenseDraftSession $draftSession): array
    {
        usort($categories, static function (Category $left, Category $right) use ($draftSession): int {
            $leftIsDefault = $draftSession->draft->defaultCategoryId?->equals($left->getId()) ?? false;
            $rightIsDefault = $draftSession->draft->defaultCategoryId?->equals($right->getId()) ?? false;
            if ($leftIsDefault !== $rightIsDefault) {
                return $leftIsDefault ? -1 : 1;
            }

            return strcasecmp((string) $left->getName(), (string) $right->getName())
                ?: strcmp($left->getId()->toRfc4122(), $right->getId()->toRfc4122());
        });

        return $categories;
    }

    /**
     * @param list<Category> $categories
     */
    private function renderList(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?int $messageId,
        array $categories,
        ?string $errorKey,
        ?string $errorText,
    ): int {
        $page = $this->validPage($draftSession, count($categories));
        return $this->draftScreen->renderFlowStep(
            $context,
            $draftSession,
            $messageId,
            $this->presentation->listPrompt($context, $draftSession, $categories),
            $this->presentation->listButtons($context, $draftSession, $categories, $page),
            $errorKey,
            $errorText,
        );
    }

    /**
     * @param list<Category> $categories
     */
    private function renderSearchResults(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?int $messageId,
        array $categories,
        ?string $errorKey,
        ?string $errorText,
    ): int {
        $page = $this->validPage($draftSession, count($categories));
        return $this->draftScreen->renderFlowStep(
            $context,
            $draftSession,
            $messageId,
            $this->presentation->searchResultPrompt($context, $draftSession, $categories),
            $this->presentation->searchButtons($context, $draftSession, $categories, $page),
            $errorKey,
            $errorText,
        );
    }

    private function renderSearchPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?int $messageId,
        ?string $errorKey,
        ?string $errorText,
    ): int {
        return $this->draftScreen->renderFlowStep(
            $context,
            $draftSession,
            $messageId,
            $this->presentation->searchPrompt($context),
            $this->presentation->searchPromptButtons($context, $draftSession),
            $errorKey,
            $errorText,
        );
    }

    private function validPage(ExpenseDraftSession $session, int $count): int
    {
        return min($session->interaction->categoryFlow->page, max(0, (int) ceil($count / self::PAGE_SIZE) - 1));
    }

    private function isSearchStep(ExpenseDraftSession $session): bool
    {
        return in_array($session->interaction->currentStep, [ExpenseDraftStep::CATEGORY_SEARCH, ExpenseDraftStep::SPLIT_SEARCH], true);
    }
}
