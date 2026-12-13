<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Application\Pagination\PaginationPage;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Expense\Application\Query\ExpenseHistoryFilters;
use App\Expense\Application\Result\ExpenseHistoryItem;
use App\Family\Application\Query\FamilySettingsView;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use App\Presentation\Telegram\Pagination\TelegramPaginationKeyboard;
use DateTimeImmutable;
use IntlDateFormatter;
use UnexpectedValueException;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseHistoryScreen
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
        private MoneyAmountFormatter $amountFormatter,
        private TelegramPaginationKeyboard $paginationKeyboard,
    ) {}

    /**
     * @param PaginationPage<ExpenseHistoryItem> $page
     */
    public function render(
        TelegramFamilyMemberContext $context,
        PaginationPage $page,
        ExpenseHistoryFilters $filters,
        ?int $messageId = null,
        ?string $noticeKey = null,
    ): int {
        $text = $this->buildText($context->activeFamily, $context->language, $page, $filters, $noticeKey);
        $keyboard = $this->buildKeyboard($context->activeFamily, $context->language, $page, $filters);

        if ($messageId === null) {
            return $this->sendNewCard($context->chatId, $text, $keyboard);
        }

        return $this->editCard($context->chatId, $messageId, $text, $keyboard, $context->language);
    }

    public function renderAccessNotice(
        TelegramFamilyMemberContext $context,
        int $messageId,
        string $noticeKey,
    ): int {
        $text = $this->trans('expense.history.header', $context->language, [
            '%{family_name}' => $this->escape($context->activeFamily->name),
        ]) . "\n\n" . $this->trans($noticeKey, $context->language);

        return $this->editCard(
            $context->chatId,
            $messageId,
            $text,
            ['inline_keyboard' => []],
            $context->language,
        );
    }

    /**
     * @param PaginationPage<ExpenseHistoryItem> $page
     */
    private function buildText(
        FamilySettingsView $family,
        string $locale,
        PaginationPage $page,
        ExpenseHistoryFilters $filters,
        ?string $noticeKey,
    ): string {
        $lines = $this->headerLines($family, $locale, $filters, $noticeKey);
        if ($page->items === []) {
            $lines[] = $this->trans(
                $this->filtersAreActive($filters)
                    ? 'expense.history.empty_filtered'
                    : 'expense.history.empty',
                $locale,
            );

            return implode("\n", $lines);
        }

        $lines[] = $this->trans('expense.history.page', $locale, [
            '%{current}' => (string) $page->pageNumber,
        ]);
        $lines[] = '';
        foreach ($page->items as $item) {
            $lines[] = $this->formatItem($family, $locale, $item);
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    private function headerLines(
        FamilySettingsView $family,
        string $locale,
        ExpenseHistoryFilters $filters,
        ?string $noticeKey,
    ): array {
        $lines = [$this->trans('expense.history.header', $locale, [
            '%{family_name}' => $this->escape($family->name),
        ])];
        if ($noticeKey !== null) {
            $lines[] = '';
            $lines[] = $this->trans($noticeKey, $locale);
        }
        if ($this->filtersAreActive($filters)) {
            $lines[] = '';
            $lines[] = $this->trans('expense.history.filters.active', $locale);
            array_push($lines, ...$this->filterSummaryLines($family, $locale, $filters));
        }

        $lines[] = '';

        return $lines;
    }

    private function formatItem(FamilySettingsView $family, string $locale, ExpenseHistoryItem $item): string
    {
        $date = $this->formatDate($item->purchaseDate, $family, $locale);
        $amount = $this->amountFormatter->format($item->amount, $item->currency, $locale);
        $store = $this->escape($item->storeName);
        $category = $this->categorySummary($item, $locale);

        return '• <b>' . $date . ' · ' . $store . '</b> — ' . $this->escape($amount) . ' · ' . $category;
    }

    /**
     * @param PaginationPage<ExpenseHistoryItem> $page
     * @return array{inline_keyboard: list<list<array{text: string, callback_data?: string, url?: string}>>}
     */
    private function buildKeyboard(
        FamilySettingsView $family,
        string $locale,
        PaginationPage $page,
        ExpenseHistoryFilters $filters,
    ): array {
        $keyboard = new InlineKeyboardBuilder();
        $this->appendFilterButtons($keyboard, $locale, $filters);
        $this->appendResultButtons($keyboard, $family, $locale, $page);
        $this->paginationKeyboard->append(
            keyboard: $keyboard,
            page: $page,
            previousLabel: $this->trans('expense.history.previous', $locale),
            previousCallbackPrefix: CallbackActions::EXPENSE_HISTORY_PREVIOUS_PREFIX,
            nextLabel: $this->trans('expense.history.next', $locale),
            nextCallbackPrefix: CallbackActions::EXPENSE_HISTORY_NEXT_PREFIX,
        );
        $keyboard->row()->button(
            $this->trans('expense.history.main_menu', $locale),
            CallbackActions::NAV_MAIN_MENU,
        );

        return $keyboard->toArray();
    }

    /**
     * @param PaginationPage<ExpenseHistoryItem> $page
     */
    private function appendResultButtons(
        InlineKeyboardBuilder $keyboard,
        FamilySettingsView $family,
        string $locale,
        PaginationPage $page,
    ): void {
        foreach ($page->items as $item) {
            $callbackData = CallbackActions::EXPENSE_HISTORY_OPEN_PREFIX . $item->expenseId->toRfc4122();
            $keyboard->row()
                ->button($this->truncateButton($this->formatDate($item->purchaseDate, $family, $locale)), $callbackData)
                ->button($this->truncateButton($item->storeName), $callbackData)
                ->button(
                    $this->truncateButton($this->amountFormatter->format($item->amount, $item->currency, $locale)),
                    $callbackData,
                );
        }
    }

    private function appendFilterButtons(
        InlineKeyboardBuilder $keyboard,
        string $locale,
        ExpenseHistoryFilters $filters,
    ): void {
        $isFiltered = $this->filtersAreActive($filters);
        $keyboard->row()->button(
            $this->trans($isFiltered ? 'expense.history.change_filters' : 'expense.history.search_filter', $locale),
            CallbackActions::EXPENSE_HISTORY_FILTERS,
        );
        if ($isFiltered) {
            $keyboard->button(
                $this->trans('expense.history.clear_filters', $locale),
                CallbackActions::EXPENSE_HISTORY_CLEAR_FILTERS,
            );
        }
        $keyboard->row();
    }

    private function categorySummary(ExpenseHistoryItem $item, string $locale): string
    {
        if (count($item->allocations) === 1) {
            return $this->escape($item->allocations[0]->categoryName);
        }
        if (count($item->allocations) > 1) {
            return $this->trans('expense.history.split_categories', $locale, [
                '%{count}' => (string) count($item->allocations),
            ]);
        }

        return $this->trans('expense.history.category_unavailable', $locale);
    }

    private function formatDate(DateTimeImmutable $date, FamilySettingsView $family, string $locale): string
    {
        $timezone = $family->timezone;
        $formatter = new IntlDateFormatter(
            $locale,
            IntlDateFormatter::MEDIUM,
            IntlDateFormatter::NONE,
            $timezone,
            IntlDateFormatter::GREGORIAN,
        );
        $formatted = $formatter->format($date);

        return $formatted === false ? $date->format('Y-m-d') : $formatted;
    }

    private function filtersAreActive(ExpenseHistoryFilters $filters): bool
    {
        return $filters->isActive();
    }

    /** @return list<string> */
    private function filterSummaryLines(
        FamilySettingsView $family,
        string $locale,
        ExpenseHistoryFilters $filters,
    ): array {
        $lines = [];
        if ($filters->storeIds !== []) {
            $lines[] = $this->trans('expense.history.filters.store_active', $locale, [
                '%count%' => count($filters->storeIds),
            ]);
        }
        if ($filters->categoryIds !== []) {
            $lines[] = $this->trans('expense.history.filters.category_active', $locale, [
                '%count%' => count($filters->categoryIds),
            ]);
        }
        if ($filters->purchaseDateFrom !== null || $filters->purchaseDateTo !== null) {
            $lines[] = $this->dateFilterSummary($family, $locale, $filters);
        }
        if ($filters->hasAmountRange() && $filters->currency !== null) {
            $lines[] = $this->amountFilterSummary($locale, $filters);
        }

        return $lines;
    }

    private function dateFilterSummary(
        FamilySettingsView $family,
        string $locale,
        ExpenseHistoryFilters $filters,
    ): string {
        $from = $filters->purchaseDateFrom === null
            ? $this->trans('expense.history.filters.any_date', $locale)
            : $this->formatDate($filters->purchaseDateFrom, $family, $locale);
        $to = $filters->purchaseDateTo === null
            ? $this->trans('expense.history.filters.any_date', $locale)
            : $this->formatDate($filters->purchaseDateTo, $family, $locale);

        return $this->trans('expense.history.filters.date_range', $locale, [
            '%{from}' => $from,
            '%{to}' => $to,
        ]);
    }

    private function amountFilterSummary(string $locale, ExpenseHistoryFilters $filters): string
    {
        $currency = $filters->currency;
        if ($currency === null || $filters->amountFromMinorUnits === null || $filters->amountToMinorUnits === null) {
            return '';
        }

        $from = MoneyAmount::fromInt((int) $filters->amountFromMinorUnits, CurrencyCode::fromString($currency));
        $to = MoneyAmount::fromInt((int) $filters->amountToMinorUnits, CurrencyCode::fromString($currency));

        return $this->trans('expense.history.filters.amount_range', $locale, [
            '%{from}' => $this->amountFormatter->format($from->toDecimalString(), $currency, $locale),
            '%{to}' => $this->amountFormatter->format($to->toDecimalString(), $currency, $locale),
        ]);
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function trans(string $key, string $locale, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, null, $locale);
    }

    private function truncateButton(string $label): string
    {
        if (preg_match('/^.{0,60}/us', $label, $matches) === 1) {
            return $matches[0];
        }

        return $label;
    }

    /**
     * @param array{inline_keyboard: list<list<array{text: string, callback_data?: string, url?: string}>>} $keyboard
     */
    private function editCard(
        int $chatId,
        int $messageId,
        string $text,
        array $keyboard,
        string $locale,
    ): int {
        return $this->telegramClient->editMessageOrReplace(
            $chatId,
            $messageId,
            $text,
            $keyboard,
            $this->trans('expense.history.card_moved', $locale),
        );
    }

    /**
     * @param array{inline_keyboard: list<list<array{text: string, callback_data?: string, url?: string}>>} $keyboard
     */
    private function sendNewCard(int $chatId, string $text, array $keyboard): int
    {
        $response = $this->telegramClient->sendMessage(
            chatId: $chatId,
            text: $text,
            replyMarkup: $keyboard,
        );
        $messageId = $response['result']['message_id'] ?? null;

        if (!is_int($messageId) && !(is_string($messageId) && ctype_digit($messageId))) {
            throw new UnexpectedValueException('Telegram did not return the sent history message ID.');
        }

        return (int) $messageId;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
