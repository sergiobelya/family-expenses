<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Family\Domain\Entity\Family;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use DateTimeImmutable;
use IntlDateFormatter;
use UnexpectedValueException;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseHistoryFilterScreen
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
        private MoneyAmountFormatter $amountFormatter,
        private ExpenseHistoryFilterKeyboard $keyboard,
        private ExpenseHistoryInteractionStateRepository $stateRepository,
    ) {}

    public function renderAndSave(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ?string $notice = null,
    ): void {
        $keyboard = $this->keyboard->build($context, $state);
        $messageId = $this->renderCard(
            $context,
            $state->cardMessageId,
            $this->buildText($context, $state, $notice),
            $keyboard->keyboard,
        );

        $rendered = $state->withCardMessageId($messageId)->withSelectorOptions($keyboard->page, $keyboard->optionIds);
        $this->stateRepository->save($context->telegramUserId, $rendered);
    }

    private function buildText(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ?string $notice,
    ): string {
        $lines = [$this->trans('expense.history.header', $context, [
            '%{family_name}' => $this->escape((string) $context->activeFamily->getName()),
        ]), '', $this->viewPrompt($context, $state)];
        if ($notice !== null) {
            $lines[] = '';
            $lines[] = $notice;
        }
        if ($state->view === ExpenseHistoryView::FILTERS) {
            array_push($lines, ...$this->editingFilterLines($context, $state));
        }

        return implode("\n", $lines);
    }

    private function viewPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
    ): string {
        return match ($state->view) {
            ExpenseHistoryView::FILTERS => $this->trans('expense.history.filters.prompt', $context),
            ExpenseHistoryView::STORE_SELECTOR => $this->trans('expense.history.filters.store_prompt', $context),
            ExpenseHistoryView::CATEGORY_SELECTOR => $this->trans('expense.history.filters.category_prompt', $context),
            ExpenseHistoryView::CURRENCY_SELECTOR => $this->trans('expense.history.filters.currency_prompt', $context),
            ExpenseHistoryView::DATE_INPUT => $this->trans('expense.history.filters.date_prompt', $context),
            ExpenseHistoryView::AMOUNT_INPUT => $this->trans('expense.history.filters.amount_prompt', $context, [
                '%{currency}' => $state->editingCurrency ?? (string) $context->activeFamily->getReportingCurrency(),
            ]),
            ExpenseHistoryView::PAGE => throw new UnexpectedValueException('History page is not a filter view.'),
            ExpenseHistoryView::DELETE_CONFIRMATION => throw new UnexpectedValueException('Delete confirmation is not a filter view.'),
        };
    }

    /** @return list<string> */
    private function editingFilterLines(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
    ): array {
        $filters = $state->editingFilters ?? throw new UnexpectedValueException('Expense history filter state is missing.');
        $lines = [];
        if ($filters->storeIds !== []) {
            $lines[] = $this->trans('expense.history.filters.store_active', $context, [
                '%count%' => count($filters->storeIds),
            ]);
        }
        if ($filters->categoryIds !== []) {
            $lines[] = $this->trans('expense.history.filters.category_active', $context, [
                '%count%' => count($filters->categoryIds),
            ]);
        }
        if ($filters->purchaseDateFrom !== null || $filters->purchaseDateTo !== null) {
            $lines[] = $this->dateRange($context->activeFamily, $context->language, $filters->purchaseDateFrom, $filters->purchaseDateTo);
        }
        if ($filters->hasAmountRange() && $filters->currency !== null) {
            $lines[] = $this->amountRange($context->language, $filters->amountFromMinorUnits, $filters->amountToMinorUnits, $filters->currency);
        }
        if ($lines === []) {
            $lines[] = $this->trans('expense.history.filters.none', $context);
        }

        return $lines;
    }

    private function dateRange(
        Family $family,
        string $locale,
        ?DateTimeImmutable $from,
        ?DateTimeImmutable $to,
    ): string {
        $fromLabel = $from === null ? $this->trans('expense.history.filters.any_date', $locale) : $this->formatDate($from, $family, $locale);
        $toLabel = $to === null ? $this->trans('expense.history.filters.any_date', $locale) : $this->formatDate($to, $family, $locale);

        return $this->trans('expense.history.filters.date_range', $locale, [
            '%{from}' => $fromLabel,
            '%{to}' => $toLabel,
        ]);
    }

    private function amountRange(
        string $locale,
        ?string $fromMinorUnits,
        ?string $toMinorUnits,
        string $currency,
    ): string {
        if ($fromMinorUnits === null || $toMinorUnits === null) {
            return '';
        }
        $currencyCode = CurrencyCode::fromString($currency);
        $from = MoneyAmount::fromInt((int) $fromMinorUnits, $currencyCode)->toDecimalString();
        $to = MoneyAmount::fromInt((int) $toMinorUnits, $currencyCode)->toDecimalString();

        return $this->trans('expense.history.filters.amount_range', $locale, [
            '%{from}' => $this->amountFormatter->format($from, $currency, $locale),
            '%{to}' => $this->amountFormatter->format($to, $currency, $locale),
        ]);
    }

    private function formatDate(DateTimeImmutable $date, Family $family, string $locale): string
    {
        $formatter = new IntlDateFormatter(
            $locale,
            IntlDateFormatter::MEDIUM,
            IntlDateFormatter::NONE,
            (string) $family->getTimezone(),
            IntlDateFormatter::GREGORIAN,
        );
        $formatted = $formatter->format($date);

        return $formatted === false ? $date->format('Y-m-d') : $formatted;
    }

    /**
     * @param array{inline_keyboard: list<list<array{text: string, callback_data?: string, url?: string}>>} $markup
     */
    private function renderCard(
        TelegramFamilyMemberContext $context,
        int $messageId,
        string $text,
        array $markup,
    ): int {
        return $this->telegramClient->editMessageOrReplace(
            $context->chatId,
            $messageId,
            $text,
            $markup,
            $this->trans('expense.history.card_moved', $context),
        );
    }

    /** @param array<string, int|string> $parameters */
    private function trans(string $key, TelegramFamilyMemberContext|string $context, array $parameters = []): string
    {
        $locale = $context instanceof TelegramFamilyMemberContext ? $context->language : $context;

        return $this->translator->trans($key, $parameters, null, $locale);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
