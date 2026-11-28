<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Catalog\Application\Query\ListCategoriesQuery;
use App\Catalog\Domain\Entity\Category;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\Query\GetExpenseStoreQuery;
use App\Expense\Domain\Entity\ExpenseStore;
use App\Expense\Domain\ExpenseDraft;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseDraftScreen
{
    public function __construct(
        private ExpenseCardRenderer $cardRenderer,
        private ExpenseDraftCallbackData $callbackData,
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private MoneyAmountFormatter $amountFormatter,
    ) {
    }

    public function renderDraft(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ?int $messageId,
        ?string $errorKey = null
    ): int {
        $prompt = $this->trans('expense.add.store.prompt', $context);
        $error = $errorKey === null ? null : $this->trans($errorKey, $context);
        $text = $this->cardRenderer->buildCardText(
            $context->activeFamily,
            $draft,
            null,
            null,
            $prompt,
            $error,
            $context->language
        );
        $renderedMessageId = $this->cardRenderer->render($context->chatId, $messageId, $text, []);

        return $renderedMessageId;
    }

    public function renderAmountPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ?int $messageId,
        ?string $errorKey = null
    ): int {
        $store = $this->expenseStore($context, $draft);
        $currency = $draft->currency ?? (string) $context->activeFamily->getDefaultExpenseCurrency();
        $prompt = $this->translator->trans(
            'expense.amount.prompt',
            ['%{currency}' => $currency, '%{example_amount}' => '125.50'],
            null,
            $context->language
        );
        $error = $errorKey === null ? null : $this->trans($errorKey, $context);
        $text = $this->cardRenderer->buildCardText(
            $context->activeFamily,
            $draft,
            $store,
            null,
            $prompt,
            $error,
            $context->language
        );

        return $this->cardRenderer->render($context->chatId, $messageId, $text, []);
    }

    public function renderCategoryPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ?int $messageId,
        ?string $errorKey = null
    ): int {
        $currency = $draft->currency ?? (string) $context->activeFamily->getDefaultExpenseCurrency();
        $amount = $draft->amount === null
            ? ''
            : $this->amountFormatter->formatNumber($draft->amount, $currency, $context->language);
        $prompt = $this->trans('expense.add.category.prompt', $context, [
            '%{amount}' => $amount,
            '%{currency}' => $currency,
        ]);

        return $this->renderFlowStep($context, $draft, $messageId, $prompt, [], $errorKey);
    }

    /** @param list<array{text: string, callback: string, row?: int}> $buttons */
    public function renderFlowStep(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ?int $messageId,
        string $prompt,
        array $buttons,
        ?string $errorKey = null,
        ?string $errorText = null
    ): int {
        $text = $this->cardRenderer->buildCardText(
            $context->activeFamily,
            $draft,
            $this->expenseStore($context, $draft),
            $this->allocationRows($context, $draft),
            $prompt,
            $errorText ?? ($errorKey === null ? null : $this->trans($errorKey, $context)),
            $context->language
        );

        $renderedMessageId = $this->cardRenderer->render($context->chatId, $messageId, $text, $buttons);
        $draft->setCardMessage($renderedMessageId);

        return $renderedMessageId;
    }

    /** @return array<string, string> */
    public function categoryNames(TelegramFamilyMemberContext $context): array
    {
        /** @var list<Category> $categories */
        $categories = $this->messageBusDispatcher->dispatchQuery(new ListCategoriesQuery(
            $context->activeFamily->getId(),
            $context->user->getId()
        ));
        $names = [];
        foreach ($categories as $category) {
            $names[$category->getId()->toRfc4122()] = (string) $category->getName();
        }

        return $names;
    }

    public function expenseStoreName(TelegramFamilyMemberContext $context, ExpenseDraft $draft): ?string
    {
        return $this->expenseStore($context, $draft)?->getName();
    }

    public function renderReviewSummary(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ?int $messageId
    ): int {
        return $this->renderFlowStep($context, $draft, $messageId, $this->trans('expense.add.review.pending', $context), []);
    }

    public function showExpired(
        TelegramFamilyMemberContext $context,
        ?int $messageId,
        ?string $token,
        ?int $revision,
        string $messageKey = 'expense.add.expired.message'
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

        $this->cardRenderer->render(
            $context->chatId,
            $messageId,
            $this->trans($messageKey, $context),
            $buttons
        );
    }

    public function closeExpiredCard(
        TelegramFamilyMemberContext $context,
        ?int $messageId,
        string $messageKey = 'expense.add.expired.message'
    ): void {
        if ($messageId === null) {
            return;
        }

        $this->cardRenderer->render(
            $context->chatId,
            $messageId,
            $this->trans($messageKey, $context),
            []
        );
    }

    public function closeMovedCard(int $chatId, int $messageId): void
    {
        $this->cardRenderer->closeMovedCard($chatId, $messageId);
    }

    public function showUnexpectedInput(TelegramFamilyMemberContext $context, ExpenseDraft $draft): void
    {
        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $this->trans('expense.add.input.unexpected', $context),
            replyMarkup: [
                'inline_keyboard' => [[
                    [
                        'text' => $this->trans('expense.add.input.show_card', $context),
                        'callback_data' => $this->callbackData->forDraft($draft, CallbackActions::EXPENSE_SHOW_CARD_ACTION),
                    ],
                ]],
            ]
        );
    }

    public function showSaveInProgress(TelegramFamilyMemberContext $context): void
    {
        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $this->trans('expense.add.save.in_progress', $context)
        );
    }

    public function showSaveUnknown(TelegramFamilyMemberContext $context, ExpenseDraft $draft): int
    {
        $messageId = $this->cardRenderer->render(
            $context->chatId,
            $draft->cardMessageId,
            $this->trans('expense.add.save.error', $context),
            [
                [
                    'text' => $this->trans('expense.add.save.retry', $context),
                    'callback' => $this->callbackData->forDraft($draft, CallbackActions::EXPENSE_RETRY_ACTION),
                ],
                [
                    'text' => $this->trans('expense.add.save.review_draft', $context),
                    'callback' => $this->callbackData->forDraft($draft, CallbackActions::EXPENSE_REVIEW_DRAFT_ACTION),
                ],
            ]
        );

        return $messageId;
    }

    private function expenseStore(TelegramFamilyMemberContext $context, ExpenseDraft $draft): ?ExpenseStore
    {
        if ($draft->storeId === null) {
            return null;
        }

        /** @var ExpenseStore|null $store */
        $store = $this->messageBusDispatcher->dispatchQuery(new GetExpenseStoreQuery(
            $context->activeFamily->getId(),
            $context->user->getId(),
            $draft->storeId
        ));

        return $store;
    }

    /** @return list<ExpenseCategoryAllocationView> */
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
                    $context
                ),
                amount: $allocation->amount,
            );
        }

        return $rows;
    }

    /** @param array<string, mixed> $parameters */
    public function trans(string $key, TelegramUserContext $context, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, null, $context->language);
    }
}
