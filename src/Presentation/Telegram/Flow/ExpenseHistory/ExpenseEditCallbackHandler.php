<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Catalog\Application\Query\GetStoreQuery;
use App\Catalog\Application\Query\ListCategoriesQuery;
use App\Catalog\Domain\Entity\Category;
use App\Catalog\Domain\Entity\Store;
use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseEditCallbackHandler
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private MessageBusDispatcherInterface $messageBus,
        private ExpenseEditSessionPresenter $sessionPresenter,
        private ExpenseEditSessionValidator $sessionValidator,
        private ExpenseEditSaveHandler $saveHandler,
        private ExpenseEditCallbackData $callbackData,
        private ExpenseEditConversionAction $conversionAction,
        private ExpenseEditConversionCallbackHandler $conversionCallbackHandler,
        private TranslatorInterface $translator,
    ) {}

    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseEditSession $session,
        string $action,
    ): void {
        if ($action === 'cancel') {
            $this->answer($update);
            $this->sessionPresenter->returnToDetails($context, $state, null);
            return;
        }
        if ($this->conversionCallbackHandler->supports($action)) {
            $this->conversionCallbackHandler->handle($update, $context, $state, $session, $action);
            return;
        }
        if ($action === 'save') {
            if ($session->expenseVersion < 1) {
                $this->answer($update, $context, 'expense.history.edit.stale_revision', true);
                $this->sessionPresenter->returnToDetails($context, $state, 'expense.history.edit.stale_revision');
                return;
            }
            if ($session->familySettingsChanged(
                CurrencyCode::fromString($context->activeFamily->reportingCurrency),
                $context->activeFamily->defaultExchangeRateProvider,
                Timezone::fromString($context->activeFamily->timezone),
            )) {
                $session = $this->conversionAction->prepare($context, $session, $update->updateId);
                $key = 'expense.history.edit.conversion_settings_changed';
                $this->answer($update, $context, $key, true);
                $this->sessionPresenter->render(
                    $context,
                    $state,
                    $session,
                    error: $this->translator->trans($key, [], null, $context->language),
                );
                return;
            }
            $session = $this->conversionAction->prepare($context, $session, $update->updateId);
            $this->saveHandler->save($update, $context, $state, $session);
            return;
        }
        if ($action === 'review') {
            $this->review($update, $context, $state, $session);
            return;
        }
        if ($action === 'add') {
            $this->addAllocation($update, $context, $state, $session);
            return;
        }
        if (str_starts_with($action, 'u:')) {
            $this->selectCurrency($update, $context, $state, $session, strtoupper(substr($action, 2)));
            return;
        }
        if (($storeId = $this->callbackData->storeId($action)) !== null) {
            $this->selectStore($update, $context, $state, $session, $storeId);
            return;
        }
        if (($category = $this->callbackData->category($action)) !== null) {
            $this->selectCategory($update, $context, $state, $session, $category['index'], $category['id']);
            return;
        }
        $this->handleNavigation($update, $context, $state, $session, $action);
    }

    private function handleNavigation(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseEditSession $session,
        string $action,
    ): void {
        $next = $this->transitionForAction($session, $action);
        if ($next !== null) {
            $this->answer($update);
            $this->sessionPresenter->render($context, $state, $next);
            return;
        }
        if (preg_match('/^(ar|aa|ax):(\d+)$/', $action, $matches) === 1) {
            $this->handleAllocationAction($update, $context, $state, $session, $matches[1], (int) $matches[2]);
            return;
        }
        if (preg_match('/^(sp|up|cp):(\d+)$/', $action, $matches) === 1) {
            $this->handlePageAction($update, $context, $state, $session, $matches[1], min((int) $matches[2], 10000));
            return;
        }
        $this->answer($update, $context, 'expense.history.edit.stale', true);
    }

    private function review(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseEditSession $session,
    ): void {
        if (!$this->sessionValidator->isReadyToSave($session)) {
            $key = 'expense.history.edit.allocation_mismatch';
            $this->answer($update, $context, $key, true);
            $this->sessionPresenter->render(
                $context,
                $state,
                $session->transition(ExpenseEditView::CATEGORIES, searchQuery: null),
                error: $this->trans($context, $key),
            );
            return;
        }
        $this->answer($update);
        $session = $this->conversionAction->prepare(
            $context,
            $session->transition(ExpenseEditView::REVIEW),
            $update->updateId,
        );
        $this->sessionPresenter->render($context, $state, $session);
    }

    private function addAllocation(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseEditSession $session,
    ): void {
        if (!$this->sessionValidator->canAddAllocation($session)) {
            $this->answer($update, $context, 'expense.add.split.error.limit', true);
            return;
        }
        $this->answer($update);
        $this->sessionPresenter->render($context, $state, $session->withAddedAllocation());
    }

    private function handleAllocationAction(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseEditSession $session,
        string $type,
        int $index,
    ): void {
        if (!isset($session->allocations[$index])) {
            $this->answer($update, $context, 'expense.history.edit.stale', true);
            return;
        }
        $next = match ($type) {
            'ar' => $session->transition(ExpenseEditView::CATEGORY, searchQuery: null, allocationIndex: $index),
            'aa' => $session->transition(ExpenseEditView::ALLOCATION_AMOUNT, allocationIndex: $index),
            default => $session->withoutAllocation($index),
        };
        $this->answer($update);
        $this->sessionPresenter->render($context, $state, $next);
    }

    private function handlePageAction(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseEditSession $session,
        string $type,
        int $page,
    ): void {
        $view = match ($type) {
            'sp' => ExpenseEditView::STORE,
            'up' => match ($session->view) {
                ExpenseEditView::CURRENCY_ALL => ExpenseEditView::CURRENCY_ALL,
                ExpenseEditView::CURRENCY_SEARCH => ExpenseEditView::CURRENCY_SEARCH,
                ExpenseEditView::CURRENCY_SEARCH_ALL => ExpenseEditView::CURRENCY_SEARCH_ALL,
                default => ExpenseEditView::CURRENCY,
            },
            default => $session->searchQuery === null ? ExpenseEditView::CATEGORY : ExpenseEditView::CATEGORY_SEARCH,
        };
        $this->answer($update);
        $this->sessionPresenter->render(
            $context,
            $state,
            $session->transition($view, $page, $session->searchQuery, $session->allocationIndex),
        );
    }

    private function transitionForAction(ExpenseEditSession $session, string $action): ?ExpenseEditSession
    {
        return match ($action) {
            'home', 'continue' => $session->transition(ExpenseEditView::EDIT),
            'store' => $session->transition(ExpenseEditView::STORE, searchQuery: null),
            'ss' => $session->transition(ExpenseEditView::STORE_SEARCH, searchQuery: null),
            'amount_menu' => $session->transition(ExpenseEditView::AMOUNT_MENU),
            'amount' => $session->transition(ExpenseEditView::AMOUNT_INPUT),
            'currencies' => $session->transition(ExpenseEditView::CURRENCY, searchQuery: null),
            'ua' => $session->transition(ExpenseEditView::CURRENCY_ALL, searchQuery: null),
            'ur' => $session->transition(ExpenseEditView::CURRENCY, searchQuery: null),
            'us' => $session->transition(
                in_array($session->view, [ExpenseEditView::CURRENCY_ALL, ExpenseEditView::CURRENCY_SEARCH_ALL], true)
                    ? ExpenseEditView::CURRENCY_SEARCH_ALL
                    : ExpenseEditView::CURRENCY_SEARCH,
                searchQuery: null,
            ),
            'allocations' => $session->transition(ExpenseEditView::CATEGORIES, searchQuery: null),
            'cs' => $session->transition(ExpenseEditView::CATEGORY_SEARCH, searchQuery: null),
            'date' => $session->transition(ExpenseEditView::DATE),
            default => null,
        };
    }

    private function selectStore(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseEditSession $session,
        StoreId $storeId,
    ): void {
        $store = $this->messageBus->dispatchQuery(new GetStoreQuery(
            $context->activeFamily->familyId,
            $context->user->getId(),
            $storeId,
        ));
        if (!$store instanceof Store) {
            $this->selectionUnavailable($update, $context, $state, $session, 'store_unavailable');
            return;
        }
        $this->answer($update);
        $this->sessionPresenter->render($context, $state, $session->withStore($store->getId(), (string) $store->getName()));
    }

    private function selectCategory(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseEditSession $session,
        int $index,
        CategoryId $categoryId,
    ): void {
        if ($session->allocationIndex !== $index || !isset($session->allocations[$index])) {
            $this->answer($update, $context, 'expense.history.edit.stale', true);
            return;
        }
        $selected = $this->findCategory($context, $categoryId);
        if ($selected === null) {
            $this->selectionUnavailable($update, $context, $state, $session, 'category_unavailable');
            return;
        }
        if ($this->isDuplicateCategory($session, $index, $categoryId)) {
            $key = 'expense.add.split.error.duplicate';
            $this->answer($update, $context, $key, true);
            $this->sessionPresenter->render($context, $state, $session, error: $this->trans($context, $key));
            return;
        }
        $old = $session->allocations[$index];
        $next = $session->withAllocation(
            $index,
            new ExpenseEditAllocation($selected->getId(), (string) $selected->getName(), $old->amount),
        );
        $this->answer($update);
        $this->sessionPresenter->render($context, $state, $next);
    }

    private function findCategory(TelegramFamilyMemberContext $context, CategoryId $categoryId): ?Category
    {
        $categories = $this->messageBus->dispatchQuery(new ListCategoriesQuery(
            $context->activeFamily->familyId,
            $context->user->getId(),
        ));
        foreach ($categories as $category) {
            if ($category instanceof Category && $category->getId()->equals($categoryId)) {
                return $category;
            }
        }
        return null;
    }

    private function isDuplicateCategory(ExpenseEditSession $session, int $index, CategoryId $categoryId): bool
    {
        foreach ($session->allocations as $otherIndex => $allocation) {
            if ($otherIndex !== $index && $allocation->categoryId?->equals($categoryId)) {
                return true;
            }
        }
        return false;
    }

    private function selectCurrency(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseEditSession $session,
        string $currency,
    ): void {
        try {
            $code = CurrencyCode::fromString($currency);
        } catch (InvalidValueException) {
            $this->answer($update, $context, 'expense.history.edit.stale', true);
            return;
        }
        $next = $session->withCurrency((string) $code);
        $notice = $this->sessionValidator->isReadyToSave($next) ? null : 'expense.history.edit.adjust_allocations';
        $this->answer($update);
        $this->sessionPresenter->render($context, $state, $next, $notice);
    }

    private function selectionUnavailable(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseEditSession $session,
        string $key,
    ): void {
        $key = 'expense.history.edit.' . $key;
        $this->answer($update, $context, $key, true);
        $this->sessionPresenter->render($context, $state, $session, error: $this->trans($context, $key));
    }

    private function answer(
        TelegramUpdate $update,
        ?TelegramFamilyMemberContext $context = null,
        ?string $key = null,
        bool $showAlert = false,
    ): void {
        if ($update->callbackQueryId === null) {
            return;
        }
        $text = $context === null || $key === null ? null : $this->trans($context, $key);
        $this->telegramClient->answerCallbackQuery($update->callbackQueryId, $text, $showAlert);
    }

    private function trans(TelegramFamilyMemberContext $context, string $key): string
    {
        return $this->translator->trans($key, [], null, $context->language);
    }
}
