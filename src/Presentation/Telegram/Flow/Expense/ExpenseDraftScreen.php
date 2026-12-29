<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Catalog\Application\Query\ListCategoriesQuery;
use App\Catalog\Domain\Entity\Category;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\Conversion\ExpenseConversionCalculator;
use App\Expense\Application\Query\GetExpenseStoreQuery;
use App\Expense\Application\Draft\ExpenseDraft;
use App\Expense\Application\Draft\ExpenseDraftSavePolicy;
use App\Expense\Domain\Entity\ExpenseStore;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseDraftScreen
{
    private ExpenseConversionReviewPresenter $reviewPresenter;
    private ExpenseDraftCalendarPresenter $calendarPresenter;

    public function __construct(
        private ExpenseCardRenderer $cardRenderer,
        private ExpenseDraftCallbackData $callbackData,
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private MoneyAmountFormatter $amountFormatter,
        ?ExpenseConversionReviewAction $conversionReviewAction = null,
        ?ExpenseConversionCalculator $conversionCalculator = null,
    ) {
        $this->reviewPresenter = new ExpenseConversionReviewPresenter(
            $callbackData,
            $translator,
            $amountFormatter,
            $conversionReviewAction,
            $conversionCalculator ?? new ExpenseConversionCalculator(),
            new ExpenseDraftSavePolicy(),
        );
        $this->calendarPresenter = new ExpenseDraftCalendarPresenter($callbackData, $translator);
    }

    public function renderDraft(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        ?int $messageId,
        ?string $errorKey = null,
    ): int {
        $prompt = $this->trans('expense.add.store.prompt', $context);
        $error = $errorKey === null ? null : $this->trans($errorKey, $context);
        $text = $this->cardRenderer->buildCardText(
            $context->activeFamily,
            $session->draft,
            null,
            null,
            $prompt,
            $error,
            $context->language,
        );
        return $this->cardRenderer->render($context->chatId, $messageId, $text, []);
    }

    public function renderAmountPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        ?int $messageId,
        ?string $errorKey = null,
    ): int {
        $draft = $session->draft;
        $store = $this->expenseStore($context, $draft);
        $currency = $draft->currency ?? $context->activeFamily->defaultExpenseCurrency;
        $prompt = $this->translator->trans(
            'expense.amount.prompt',
            ['%{currency}' => $currency, '%{example_amount}' => '125.50'],
            null,
            $context->language,
        );
        $error = $errorKey === null ? null : $this->trans($errorKey, $context);
        $text = $this->cardRenderer->buildCardText(
            $context->activeFamily,
            $draft,
            $store,
            null,
            $prompt,
            $error,
            $context->language,
        );

        return $this->cardRenderer->render($context->chatId, $messageId, $text, []);
    }

    public function renderCategoryPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        ?int $messageId,
        ?string $errorKey = null,
    ): int {
        $draft = $session->draft;
        $currency = $draft->currency ?? $context->activeFamily->defaultExpenseCurrency;
        $amount = $draft->amount === null
            ? ''
            : $this->amountFormatter->formatNumber($draft->amount, $currency, $context->language);
        $prompt = $this->trans('expense.add.category.prompt', $context, [
            '%{amount}' => $amount,
            '%{currency}' => $currency,
        ]);

        return $this->renderFlowStep($context, $session, $messageId, $prompt, [], $errorKey);
    }

    /**
     * @param list<array{text: string, callback: string, row?: int}> $buttons
     */
    public function renderFlowStep(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        ?int $messageId,
        string $prompt,
        array $buttons,
        ?string $errorKey = null,
        ?string $errorText = null,
    ): int {
        $buttons = ExpenseDraftCancelButton::append(
            $context,
            $session,
            $buttons,
            $this->callbackData,
            $this->translator,
        );
        $text = $this->cardRenderer->buildCardText(
            $context->activeFamily,
            $session->draft,
            $this->expenseStore($context, $session->draft),
            $this->allocationRows($context, $session->draft),
            $prompt,
            $errorText ?? ($errorKey === null ? null : $this->trans($errorKey, $context)),
            $context->language,
        );

        $renderedMessageId = $this->cardRenderer->render($context->chatId, $messageId, $text, $buttons);
        $session->interaction->setCardMessage($renderedMessageId);

        return $renderedMessageId;
    }

    /**
     * @return array<string, string>
     */
    public function categoryNames(TelegramFamilyMemberContext $context): array
    {
        /** @var list<Category> $categories */
        $categories = $this->messageBusDispatcher->dispatchQuery(new ListCategoriesQuery(
            $context->activeFamily->familyId,
            $context->user->getId(),
        ));
        $names = [];
        foreach ($categories as $category) {
            $names[$category->getId()->toRfc4122()] = (string) $category->getName();
        }

        return $names;
    }

    public function expenseStoreName(TelegramFamilyMemberContext $context, ExpenseDraftSession $draftSession): ?string
    {
        return $this->expenseStore($context, $draftSession->draft)?->getName();
    }

    public function renderReviewSummary(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?int $messageId,
        ?string $errorKey = null,
        ?int $updateId = null,
    ): int {
        $presentation = $this->reviewPresenter->review($context, $draftSession, $updateId);

        return $this->renderFlowStep(
            $context,
            $draftSession,
            $messageId,
            $presentation->prompt,
            $presentation->buttons,
            $errorKey,
        );
    }

    public function renderRatePrompt(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        ?int $messageId,
        ?string $errorKey = null,
    ): int {
        $presentation = $this->reviewPresenter->ratePrompt($context, $session);

        return $this->renderFlowStep(
            $context,
            $session,
            $messageId,
            $presentation->prompt,
            $presentation->buttons,
            $errorKey,
        );
    }

    public function renderDatePrompt(TelegramFamilyMemberContext $context, ExpenseDraftSession $session, ?int $messageId, ?string $errorKey = null, ?string $errorText = null): int
    {
        $presentation = $this->calendarPresenter->present($context, $session);

        return $this->renderFlowStep(
            $context,
            $session,
            $messageId,
            $presentation->prompt,
            $presentation->buttons,
            $errorKey,
            $errorText,
        );
    }

    public function showExpired(
        TelegramFamilyMemberContext $context,
        ?int $messageId,
        ?string $token,
        ?int $revision,
        string $messageKey = 'expense.add.expired.message',
    ): void {
        $token ??= bin2hex(random_bytes(16));
        $revision ??= 0;
        $buttons = [
            [
                'text' => $this->trans('expense.add.expired.restart', $context),
                'callback' => $this->callbackData->forValues($token, $revision, CallbackActions::EXPENSE_EXPIRED_RESTART_ACTION),
            ],
            [
                'text' => $this->trans('expense.add.expired.close', $context),
                'callback' => $this->callbackData->forValues($token, $revision, CallbackActions::EXPENSE_EXPIRED_CLOSE_ACTION),
            ],
        ];

        $this->cardRenderer->render($context->chatId, $messageId, $this->trans($messageKey, $context), $buttons);
    }

    public function closeExpiredCard(
        TelegramFamilyMemberContext $context,
        ?int $messageId,
        string $messageKey = 'expense.add.expired.message',
    ): void {
        if ($messageId === null) {
            return;
        }

        $this->cardRenderer->render($context->chatId, $messageId, $this->trans($messageKey, $context), []);
    }

    public function closeMovedCard(int $chatId, int $messageId): void
    {
        $this->cardRenderer->closeMovedCard($chatId, $messageId);
    }

    public function showUnexpectedInput(TelegramFamilyMemberContext $context, ExpenseDraftSession $draftSession): void
    {
        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $this->trans('expense.add.input.unexpected', $context),
            replyMarkup: [
                'inline_keyboard' => [[
                    [
                        'text' => $this->trans('expense.add.input.show_card', $context),
                        'callback_data' => $this->callbackData->forDraftSession($draftSession, CallbackActions::EXPENSE_SHOW_CARD_ACTION),
                    ],
                ]],
            ],
        );
    }

    public function showSaveInProgress(TelegramFamilyMemberContext $context): void
    {
        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $this->trans('expense.add.save.in_progress', $context),
        );
    }

    private function expenseStore(TelegramFamilyMemberContext $context, ExpenseDraft $draft): ?ExpenseStore
    {
        if ($draft->storeId === null) {
            return null;
        }

        /** @var ExpenseStore|null $store */
        $store = $this->messageBusDispatcher->dispatchQuery(new GetExpenseStoreQuery(
            $context->activeFamily->familyId,
            $context->user->getId(),
            $draft->storeId,
        ));

        return $store;
    }

    /**
     * @return list<ExpenseCategoryAllocationView>
     */
    private function allocationRows(TelegramFamilyMemberContext $context, ExpenseDraft $draft): array
    {
        if ($draft->categoryAllocations === []) {
            return [];
        }

        $names = $this->categoryNames($context);
        $rows = [];
        foreach ($draft->categoryAllocations as $allocation) {
            $rows[] = new ExpenseCategoryAllocationView(
                categoryName: $names[$allocation->categoryId->toRfc4122()] ?? $this->trans(
                    'expense.add.category.unavailable_generic',
                    $context,
                ),
                amount: $allocation->amount,
            );
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public function trans(string $key, TelegramUserContext $context, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, null, $context->language);
    }
}
