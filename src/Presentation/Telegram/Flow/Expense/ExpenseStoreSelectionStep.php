<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Catalog\Application\Query\GetStoreQuery;
use App\Catalog\Application\Query\ListStoresQuery;
use App\Catalog\Application\Query\SearchStoresQuery;
use App\Catalog\Domain\Entity\Store;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

final readonly class ExpenseStoreSelectionStep implements AddExpenseStepInterface
{
    private const int MAX_SEARCH_QUERY_LENGTH = 100;

    public function __construct(
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private ExpenseDraftCallbackData $callbackData,
        private ExpenseDraftCard $draftCard,
        private ExpenseDraftScreen $draftScreen,
        private ExpenseStorePickerScreen $pickerScreen,
        private ExpenseStoreCreationHandoff $creationHandoff,
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
    ) {}

    #[\Override]
    public function supports(ExpenseDraftSession $draftSession): bool
    {
        return in_array($draftSession->interaction->currentStep, [ExpenseDraftStep::STORE, ExpenseDraftStep::STORE_SEARCH], true);
    }

    #[\Override]
    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
    ): ExpenseDraftSession {
        if ($update->callbackData !== null) {
            return $this->handleCallback($update, $context, $draftSession);
        }

        if ($draftSession->interaction->currentStep !== ExpenseDraftStep::STORE_SEARCH || $update->text === null) {
            $this->draftScreen->showUnexpectedInput($context, $draftSession);
            return $draftSession;
        }

        return $this->search($context, $draftSession, $update->text);
    }

    #[\Override]
    public function render(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?int $messageId,
        ?string $errorKey = null,
    ): int {
        if ($draftSession->interaction->currentStep === ExpenseDraftStep::STORE_SEARCH) {
            if ($draftSession->interaction->storeSearchQuery === null) {
                return $this->pickerScreen->renderSearchPrompt($context, $draftSession, $messageId, $errorKey);
            }

            [$results, $noticeKey] = $this->findMatches($context, $draftSession->interaction->storeSearchQuery);

            return $this->pickerScreen->renderSearchResults(
                $context,
                $draftSession,
                $messageId,
                $draftSession->interaction->storeSearchQuery,
                $results,
                $errorKey ?? $noticeKey,
            );
        }

        return $this->pickerScreen->renderList(
            $context,
            $draftSession,
            $messageId,
            errorMessage: $errorKey === null ? null : $this->draftScreen->trans($errorKey, $context),
        );
    }

    private function handleCallback(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draft,
    ): ExpenseDraftSession {
        $callback = $this->callbackData->parse((string) $update->callbackData);
        if ($callback === null) {
            return $draft;
        }

        $action = $callback['action'];
        if (str_starts_with($action, CallbackActions::EXPENSE_STORE_SELECT_ACTION_PREFIX)) {
            $storeId = $this->callbackData->storeIdFromAction($action);
            $store = null;
            if ($storeId !== null) {
                /** @var Store|null $store */
                $store = $this->messageBusDispatcher->dispatchQuery(new GetStoreQuery(
                    $context->activeFamily->familyId,
                    $context->user->getId(),
                    $storeId,
                ));
            }
            if ($store === null) {
                $storeName = $this->translator->trans('expense.add.store.selected', [], null, $context->language);
                $error = $this->translator->trans(
                    'expense.add.store.unavailable',
                    ['%{store_name}' => htmlspecialchars($storeName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')],
                    null,
                    $context->language,
                );
                $this->answerCallback($update, $error);
                return $this->renderList($context, $draft, 0, $error);
            }

            $this->answerCallback($update);
            $draft->interaction->clearPendingCreatedStore();
            $draft->draft->setStore($store->getId(), $store->getDefaultCategoryId());
            if ($draft->interaction->returnStep === 'review') {
                if (!$draft->draft->categoryCustomized) {
                    $allocations = $store->getDefaultCategoryId() !== null && $draft->draft->amount !== null
                        ? [new ExpenseAllocationData($store->getDefaultCategoryId(), $draft->draft->amount)]
                        : [];
                    $draft->draft->setCategoryAllocations($allocations, false);
                }
                $draft->interaction->setStep(ExpenseDraftStep::REVIEW);
                $this->draftScreen->renderReviewSummary(
                    $context,
                    $draft,
                    $draft->interaction->cardMessageId,
                    updateId: $update->updateId,
                );
                return $draft;
            }
            $draft->interaction->setStep(ExpenseDraftStep::AMOUNT, 'amount');
            $this->draftCard->render(
                $context,
                $draft,
                $draft->interaction->cardMessageId,
                updateId: $update->updateId,
            );
            return $draft;
        }

        if (str_starts_with($action, CallbackActions::EXPENSE_STORE_PAGE_ACTION_PREFIX)) {
            $pageValue = substr($action, strlen(CallbackActions::EXPENSE_STORE_PAGE_ACTION_PREFIX));
            if (ctype_digit($pageValue)) {
                $this->answerCallback($update);
                return $this->renderList($context, $draft, (int) $pageValue);
            }
        }

        if ($action === CallbackActions::EXPENSE_STORE_SEARCH_ACTION) {
            $this->answerCallback($update);
            $draft->interaction->setStoreSearchQuery(null);
            $draft->interaction->setStep(ExpenseDraftStep::STORE_SEARCH, 'store_search');
            $this->renderPrompt($context, $draft);
            return $draft;
        }

        if ($action === CallbackActions::EXPENSE_STORE_SEARCH_BACK_ACTION) {
            $this->answerCallback($update);
            $draft->interaction->setStoreSearchQuery(null);
            $draft->interaction->setStep(ExpenseDraftStep::STORE);
            return $this->renderList($context, $draft);
        }

        if ($action === CallbackActions::EXPENSE_STORE_CREATE_ACTION) {
            $this->answerCallback($update);
            $prefillName = $draft->interaction->currentStep === ExpenseDraftStep::STORE_SEARCH
                ? $draft->interaction->storeSearchQuery
                : null;
            $this->creationHandoff->start($context, $draft, $prefillName);
            return $draft;
        }

        $this->answerCallback($update);
        return $draft;
    }

    private function answerCallback(TelegramUpdate $update, ?string $text = null): void
    {
        if ($update->callbackQueryId !== null) {
            $this->telegramClient->answerCallbackQuery($update->callbackQueryId, $text);
        }
    }

    private function search(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $rawQuery,
    ): ExpenseDraftSession {
        $query = trim($rawQuery);
        if (mb_strlen($query) > self::MAX_SEARCH_QUERY_LENGTH) {
            $this->renderPrompt(
                $context,
                $draftSession,
                'expense.add.store.search.too_long',
                [
                    '%count%' => self::MAX_SEARCH_QUERY_LENGTH,
                    '%maxLength%' => self::MAX_SEARCH_QUERY_LENGTH,
                ],
            );
            return $draftSession;
        }
        if ($query === '' || preg_match('/[\p{L}\p{N}]/u', $query) !== 1) {
            $this->renderPrompt($context, $draftSession, 'expense.add.store.search.empty');
            return $draftSession;
        }

        $draftSession->interaction->setStoreSearchQuery($query);
        [$results, $noticeKey] = $this->findMatches($context, $query);
        if ($noticeKey === 'expense.add.store.search.unavailable') {
            $draftSession->interaction->setStoreSearchQuery(null);
            $draftSession->interaction->setStep(ExpenseDraftStep::STORE);

            return $this->renderList(
                $context,
                $draftSession,
                errorMessage: $this->draftScreen->trans($noticeKey, $context),
            );
        }

        $messageId = $this->pickerScreen->renderSearchResults(
            $context,
            $draftSession,
            $draftSession->interaction->cardMessageId,
            $query,
            $results,
            $noticeKey,
        );
        $draftSession->interaction->setCardMessage($messageId);

        return $draftSession;
    }

    /** @return array{list<Store>, ?string} */
    private function findMatches(TelegramFamilyMemberContext $context, string $query): array
    {
        try {
            /** @var Store[] $stores */
            $stores = $this->messageBusDispatcher->dispatchQuery(new SearchStoresQuery(
                $context->activeFamily->familyId,
                $context->user->getId(),
                $query,
            ));

            return [array_values($stores), null];
        } catch (Throwable) {
            try {
                $normalizedQuery = mb_strtolower($query);
                /** @var Store[] $stores */
                $stores = $this->messageBusDispatcher->dispatchQuery(new ListStoresQuery(
                    $context->activeFamily->familyId,
                    $context->user->getId(),
                ));
                $matches = array_values(array_filter(
                    $stores,
                    static fn(Store $store): bool => str_contains(
                        mb_strtolower((string) $store->getName()),
                        $normalizedQuery,
                    ),
                ));
                return [$matches, 'expense.add.store.search.limited'];
            } catch (Throwable) {
                return [[], 'expense.add.store.search.unavailable'];
            }
        }
    }

    /**
     * @param array<string, mixed> $errorParameters
     */
    private function renderPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?string $errorKey = null,
        array $errorParameters = [],
    ): void {
        $messageId = $this->pickerScreen->renderSearchPrompt(
            $context,
            $draftSession,
            $draftSession->interaction->cardMessageId,
            $errorKey,
            $errorParameters,
        );
        $draftSession->interaction->setCardMessage($messageId);
    }

    private function renderList(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        int $page = 0,
        ?string $errorMessage = null,
    ): ExpenseDraftSession {
        $messageId = $this->pickerScreen->renderList($context, $draftSession, $draftSession->interaction->cardMessageId, $page, $errorMessage);
        $draftSession->interaction->setCardMessage($messageId);

        return $draftSession;
    }
}
