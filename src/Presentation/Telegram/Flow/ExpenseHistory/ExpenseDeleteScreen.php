<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Expense\Application\Query\ExpenseDetails;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use IntlDateFormatter;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseDeleteScreen
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
        private MoneyAmountFormatter $amountFormatter,
    ) {}

    public function render(TelegramFamilyMemberContext $context, ExpenseDetails $details, int $messageId): int
    {
        $keyboard = new InlineKeyboardBuilder();
        $keyboard->row()->button(
            $this->trans('expense.history.delete.confirm_button', $context),
            CallbackActions::EXPENSE_HISTORY_DELETE_CONFIRM,
        )->button(
            $this->trans('expense.history.delete.keep_button', $context),
            CallbackActions::EXPENSE_HISTORY_DELETE_KEEP,
        );

        return $this->telegramClient->editMessageOrReplace(
            $context->chatId,
            $messageId,
            $this->buildText($context, $details),
            $keyboard->toArray(),
            $this->trans('expense.history.card_moved', $context),
        );
    }

    private function buildText(TelegramFamilyMemberContext $context, ExpenseDetails $details): string
    {
        $family = $context->activeFamily;
        $formattedDate = (new IntlDateFormatter(
            $context->language,
            IntlDateFormatter::MEDIUM,
            IntlDateFormatter::NONE,
            (string) $family->getTimezone(),
            IntlDateFormatter::GREGORIAN,
        ))->format($details->purchaseDate);
        $date = $formattedDate === false ? $details->purchaseDate->format('Y-m-d') : $formattedDate;

        return $this->trans('expense.history.header', $context, [
            '%{family_name}' => $this->escape((string) $family->getName()),
        ]) . "\n\n"
            . $this->trans('expense.history.details.store', $context, [
                '%{store_name}' => $this->escape($details->storeName),
            ]) . "\n"
            . $this->trans('expense.history.details.date', $context, [
                '%{date}' => $this->escape($date),
            ]) . "\n"
            . $this->trans('expense.history.details.original_amount', $context, [
                '%{amount}' => $this->escape($this->amountFormatter->format(
                    $details->amount,
                    $details->currency,
                    $context->language,
                )),
            ]) . "\n\n"
            . $this->trans('expense.history.delete.prompt', $context);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function trans(string $key, TelegramFamilyMemberContext $context, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, null, $context->language);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
