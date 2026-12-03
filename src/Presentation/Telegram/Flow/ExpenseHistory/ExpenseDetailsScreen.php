<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Expense\Application\Query\ExpenseDetails;
use App\Family\Domain\Entity\Family;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use DateTimeImmutable;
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

    private function buildText(Family $family, string $locale, ExpenseDetails $details, ?string $noticeKey): string
    {
        $amount = $this->amountFormatter->format($details->amount, $details->currency, $locale);
        $reportingAmount = $this->reportingAmount($family, $locale, $details, $amount);
        $lines = [
            $this->trans('expense.history.details.header', $locale, [
                '%{family_name}' => $this->escape((string) $family->getName()),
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
        $lines[] = $reportingAmount;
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

    private function reportingAmount(Family $family, string $locale, ExpenseDetails $details, string $amount): string
    {
        $reportingCurrency = (string) $family->getReportingCurrency();
        if ($details->currency === $reportingCurrency) {
            return $this->trans('expense.history.details.reporting_amount', $locale, [
                '%{amount}' => $this->escape($amount),
            ]);
        }

        return $this->trans('expense.history.details.not_converted', $locale, [
            '%{currency}' => $this->escape($reportingCurrency),
        ]);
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
