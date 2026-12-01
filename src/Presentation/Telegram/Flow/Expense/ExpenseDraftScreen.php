<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Catalog\Application\Query\ListCategoriesQuery;
use App\Catalog\Domain\Entity\Category;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\Query\GetExpenseStoreQuery;
use App\Expense\Application\Draft\ExpenseDraft;
use App\Expense\Domain\Entity\ExpenseStore;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use IntlDateFormatter;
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
    ) {}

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
        $currency = $draft->currency ?? (string) $context->activeFamily->getDefaultExpenseCurrency();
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
        $currency = $draft->currency ?? (string) $context->activeFamily->getDefaultExpenseCurrency();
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
            $context->activeFamily->getId(),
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
    ): int {
        $buttons = [
            ['text' => $this->trans('expense.add.review.confirm', $context), 'callback' => $this->callbackData->forDraftSession($draftSession, CallbackActions::EXPENSE_CONFIRM)],
            ['text' => $this->trans('expense.add.review.edit_store', $context), 'callback' => $this->callbackData->forDraftSession($draftSession, CallbackActions::EXPENSE_EDIT_STORE)],
            ['text' => $this->trans('expense.add.review.edit_amount', $context), 'callback' => $this->callbackData->forDraftSession($draftSession, CallbackActions::EXPENSE_EDIT_AMOUNT)],
            ['text' => $this->trans('expense.add.review.edit_category', $context), 'callback' => $this->callbackData->forDraftSession($draftSession, CallbackActions::EXPENSE_EDIT_CATEGORY)],
            ['text' => $this->trans('expense.add.review.edit_date', $context), 'callback' => $this->callbackData->forDraftSession($draftSession, CallbackActions::EXPENSE_EDIT_DATE)],
        ];
        return $this->renderFlowStep($context, $draftSession, $messageId, $this->trans('expense.add.review.prompt', $context), $buttons);
    }

    public function renderDatePrompt(TelegramFamilyMemberContext $context, ExpenseDraftSession $session, ?int $messageId, ?string $errorKey = null, ?string $errorText = null): int
    {
        $month = $this->selectedCalendarMonth($context, $session);
        $buttons = $this->calendarButtons($context, $session, $month);
        return $this->renderFlowStep($context, $session, $messageId, $this->trans('expense.add.date.entry_prompt', $context), $buttons, $errorKey, $errorText);
    }

    private function selectedCalendarMonth(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): \DateTimeImmutable
    {
        $timezone = $context->activeFamily->getTimezone()->toDateTimeZone();
        $defaultMonth = ($session->draft->purchaseDate ?? new \DateTimeImmutable('today', $timezone))->setTimezone($timezone)->modify('first day of this month');
        $monthValue = str_starts_with($session->interaction->returnStep ?? '', 'date:')
            ? substr((string) $session->interaction->returnStep, 5)
            : $defaultMonth->format('Ym');

        return \DateTimeImmutable::createFromFormat('!Ym', $monthValue, $timezone) ?: $defaultMonth;
    }

    /**
     * @return list<array{text: string, callback: string, row: int}>
     * @throws \DateMalformedStringException
     */
    private function calendarButtons(TelegramFamilyMemberContext $context, ExpenseDraftSession $session, \DateTimeImmutable $month): array
    {
        $timezone = $month->getTimezone();
        $previousMonth = $month->modify('-1 month');
        $nextMonth = $month->modify('+1 month');
        $buttons = [
            ['text' => '‹ ' . $this->formatCalendarMonth($previousMonth, $context), 'callback' => $this->callbackData->forDraftSession($session, 'm:' . $previousMonth->format('Ym')), 'row' => 0],
            ['text' => $this->formatCalendarMonth($month, $context), 'callback' => $this->callbackData->forDraftSession($session, 'm:' . $month->format('Ym')), 'row' => 0],
            ['text' => $this->formatCalendarMonth($nextMonth, $context) . ' ›', 'callback' => $this->callbackData->forDraftSession($session, 'm:' . $nextMonth->format('Ym')), 'row' => 0],
        ];
        $days = (int) $month->format('t');
        $weekdayOffset = (int) $month->format('N') - 1;
        for ($blank = 0; $blank < $weekdayOffset; $blank++) {
            $buttons[] = ['text' => '·', 'callback' => $this->callbackData->forDraftSession($session, 'm:' . $month->format('Ym')), 'row' => 1];
        }
        for ($day = 1; $day <= $days; $day++) {
            $date = $month->setDate((int) $month->format('Y'), (int) $month->format('m'), $day);
            if ($date > new \DateTimeImmutable('today', $timezone) || $date < new \DateTimeImmutable('2020-01-01', $timezone)) {
                continue;
            }
            $row = 1 + intdiv($weekdayOffset + $day - 1, 7);
            $buttons[] = ['text' => (string) $day, 'callback' => $this->callbackData->forDraftSession($session, 'd:' . $date->format('Ymd')), 'row' => $row];
        }
        $buttons = [...$buttons,
            ['text' => $this->trans('expense.add.date_picker.today', $context), 'callback' => $this->callbackData->forDraftSession($session, CallbackActions::EXPENSE_DATE_TODAY), 'row' => 7],
            ['text' => $this->trans('expense.add.date_picker.yesterday', $context), 'callback' => $this->callbackData->forDraftSession($session, CallbackActions::EXPENSE_DATE_YESTERDAY), 'row' => 7],
            ['text' => $this->trans('expense.add.date_picker.type_date', $context), 'callback' => $this->callbackData->forDraftSession($session, CallbackActions::EXPENSE_DATE_TYPE), 'row' => 8],
            ['text' => $this->trans('expense.add.date_picker.back_to_review', $context), 'callback' => $this->callbackData->forDraftSession($session, CallbackActions::EXPENSE_BACK), 'row' => 8],
        ];
        return $buttons;
    }

    private function formatCalendarMonth(\DateTimeImmutable $date, TelegramFamilyMemberContext $context): string
    {
        $formatter = new IntlDateFormatter(
            $context->language,
            IntlDateFormatter::NONE,
            IntlDateFormatter::NONE,
            $date->getTimezone()->getName(),
            IntlDateFormatter::GREGORIAN,
            'LLLL yyyy',
        );
        $formatted = $formatter->format($date);

        return $formatted === false ? $date->format('Y-m') : $formatted;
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
            $context->activeFamily->getId(),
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
