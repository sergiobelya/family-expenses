<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Expense\Application\Result\ExpenseConversionView;
use App\Expense\Application\Result\ExpenseDetails;
use App\Expense\Domain\ValueObject\ExpenseConversionRateType;
use App\Family\Application\Query\FamilySettingsView;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;
use UnexpectedValueException;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseDetailsScreen
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
        private MoneyAmountFormatter $amountFormatter,
    ) {}

    public function render(
        TelegramFamilyMemberContext $context,
        ExpenseDetails $details,
        ?int $messageId,
        ?string $noticeKey = null,
    ): int {
        $text = $this->buildText($context->activeFamily, $context->language, $details, $noticeKey);
        $keyboard = $this->buildKeyboard($details, $context->language);
        if ($messageId === null) {
            return $this->sendNewCard($context->chatId, $text, $keyboard);
        }

        return $this->telegramClient->editMessageOrReplace(
            $context->chatId,
            $messageId,
            $text,
            $keyboard,
            $this->trans('expense.history.card_moved', $context->language),
        );
    }

    private function buildText(FamilySettingsView $family, string $locale, ExpenseDetails $details, ?string $noticeKey): string
    {
        $amount = $this->amountFormatter->format($details->amount, $details->currency, $locale);
        $lines = [
            $this->trans('expense.history.details.header', $locale, [
                '%{family_name}' => $this->escape($family->name),
            ]),
            '',
            $this->trans('expense.history.details.store', $locale, [
                '%{store_name}' => $this->escape($details->storeName),
            ]),
            $this->trans('expense.history.details.date', $locale, [
                '%{date}' => $this->formatDate($details->purchaseDate, $family, $locale),
            ]),
            $this->trans('expense.history.details.original_amount', $locale, ['%{amount}' => $this->escape($amount)]),
            $this->trans('expense.history.details.categories', $locale),
        ];
        $this->appendAllocations($lines, $details, $locale);
        array_push($lines, ...$this->reportingAmountLines($family, $locale, $details, $amount));
        if ($noticeKey !== null) {
            $lines[] = '';
            $lines[] = $this->trans($noticeKey, $locale);
        }

        return implode("\n", $lines);
    }

    /**
     * @param list<string> $lines
     */
    private function appendAllocations(array &$lines, ExpenseDetails $details, string $locale): void
    {
        foreach ($details->allocations as $allocation) {
            $lines[] = $this->trans('expense.history.details.allocation', $locale, [
                '%{category_name}' => $this->escape($allocation->categoryName),
                '%{amount}' => $this->escape($this->amountFormatter->format($allocation->amount, $details->currency, $locale)),
            ]);
        }
    }

    /** @return list<string> */
    private function reportingAmountLines(FamilySettingsView $family, string $locale, ExpenseDetails $details, string $amount): array
    {
        $reportingCurrency = $family->reportingCurrency;
        if ($details->currency === $reportingCurrency) {
            return [$this->trans('expense.history.details.reporting_amount', $locale, [
                '%{amount}' => $this->escape($amount),
            ])];
        }

        $conversion = $details->conversion;
        if (
            $conversion === null
            || $conversion->sourceCurrency !== $details->currency
            || $conversion->targetCurrency !== $reportingCurrency
        ) {
            return [$this->trans('expense.history.details.not_converted', $locale, [
                '%{currency}' => $this->escape($reportingCurrency),
            ])];
        }

        return $this->savedConversionLines($conversion, $locale);
    }

    /** @return list<string> */
    private function savedConversionLines(ExpenseConversionView $conversion, string $locale): array
    {
        $amount = $this->amountFormatter->format($conversion->convertedAmount, $conversion->targetCurrency, $locale);
        $rate = $this->amountFormatter->formatNumber($conversion->rate, $conversion->targetCurrency, $locale);
        $rateDate = $this->escape($this->formatRateDate($conversion->rateDate, $locale));
        $lines = [$this->trans('expense.history.details.reporting_amount', $locale, [
            '%{amount}' => $this->escape($amount),
        ])];

        if ($conversion->rateType === ExpenseConversionRateType::AUTOMATIC) {
            $lines[] = $this->trans('expense.history.details.conversion_automatic', $locale, [
                '%{rate}' => $this->escape($rate),
                '%{provider}' => $this->escape($conversion->provider ?? ''),
                '%{rate_date}' => $rateDate,
            ]);
        } else {
            $lines[] = $this->trans('expense.history.details.conversion_manual', $locale, [
                '%{rate}' => $this->escape($rate),
                '%{rate_date}' => $rateDate,
            ]);
        }

        if ($conversion->providerFallbackUsed) {
            $lines[] = $this->trans('expense.history.details.provider_fallback', $locale, [
                '%{provider}' => $this->escape(strtoupper($conversion->requestedProvider ?? '')),
            ]);
        }

        return $lines;
    }

    /**
     * @return array{inline_keyboard: list<list<array{text: string, callback_data?: string, url?: string}>>}
     */
    private function buildKeyboard(ExpenseDetails $details, string $locale): array
    {
        $keyboard = new InlineKeyboardBuilder();
        if ($details->isAuthor) {
            $keyboard->row()->button(
                $this->trans('expense.history.details.edit', $locale),
                CallbackActions::EXPENSE_HISTORY_EDIT_PREFIX . $details->expenseId->toRfc4122(),
            )->button(
                $this->trans('expense.history.details.delete', $locale),
                CallbackActions::EXPENSE_HISTORY_DELETE_PREFIX . $details->expenseId->toRfc4122(),
            );
        }
        $keyboard->row()->button(
            $this->trans('expense.history.details.back', $locale),
            CallbackActions::EXPENSE_HISTORY_BACK,
        );

        return $keyboard->toArray();
    }

    private function formatDate(DateTimeImmutable $date, FamilySettingsView $family, string $locale): string
    {
        $formatter = new IntlDateFormatter(
            $locale,
            IntlDateFormatter::MEDIUM,
            IntlDateFormatter::NONE,
            $family->timezone,
            IntlDateFormatter::GREGORIAN,
        );
        $formatted = $formatter->format($date);

        return $formatted === false ? $date->format('Y-m-d') : $formatted;
    }

    private function formatRateDate(DateTimeImmutable $date, string $locale): string
    {
        $formatter = new IntlDateFormatter(
            $locale,
            IntlDateFormatter::MEDIUM,
            IntlDateFormatter::NONE,
            'UTC',
            IntlDateFormatter::GREGORIAN,
        );
        $formatted = $formatter->format($date->setTimezone(new DateTimeZone('UTC')));

        return $formatted === false ? $date->format('Y-m-d') : $formatted;
    }

    /**
     * @param array{inline_keyboard: list<list<array{text: string, callback_data?: string, url?: string}>>} $keyboard
     */
    private function sendNewCard(int $chatId, string $text, array $keyboard): int
    {
        $response = $this->telegramClient->sendMessage($chatId, $text, $keyboard);
        $messageId = $response['result']['message_id'] ?? null;
        if (!is_int($messageId) && !(is_string($messageId) && ctype_digit($messageId))) {
            throw new UnexpectedValueException('Telegram did not return the sent expense details message ID.');
        }

        return (int) $messageId;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function trans(string $key, string $locale, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, null, $locale);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
