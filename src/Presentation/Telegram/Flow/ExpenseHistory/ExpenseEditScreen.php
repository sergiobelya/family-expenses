<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Expense\Application\Conversion\ExpenseConversionCalculator;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use DateTimeImmutable;
use IntlDateFormatter;
use Symfony\Contracts\Translation\TranslatorInterface;
use UnexpectedValueException;

final readonly class ExpenseEditScreen
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private ExpenseEditSelectorScreen $selectorScreen,
        private TranslatorInterface $translator,
        private MoneyAmountFormatter $amountFormatter,
        private ExpenseEditCallbackData $callbackData,
        private ExpenseEditSessionValidator $sessionValidator,
        private ExpenseEditConversionPresentation $conversionPresentation,
    ) {}

    public function render(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        ?int $messageId,
        ?string $notice = null,
        ?string $error = null,
    ): int {
        $keyboard = new InlineKeyboardBuilder();
        $text = match ($session->view) {
            ExpenseEditView::EDIT => $this->renderEdit($context, $session, $keyboard, $notice, $error),
            ExpenseEditView::REVIEW => $this->renderReview($context, $session, $keyboard, $notice, $error),
            ExpenseEditView::AMOUNT_MENU => $this->renderAmountMenu($context, $session, $keyboard),
            ExpenseEditView::RATE_INPUT => $this->renderRatePrompt($context, $session, $keyboard, $error),
            ExpenseEditView::AMOUNT_INPUT, ExpenseEditView::DATE, ExpenseEditView::ALLOCATION_AMOUNT
                => $this->renderInputPrompt($context, $session, $keyboard, $error),
            default => $this->selectorScreen->render($context, $session, $keyboard, $error),
        };
        $keyboard->row()->button($this->trans($context, 'expense.history.edit.cancel'), $this->callbackData->forSession($session, 'cancel'));

        return $this->renderCard($context, $messageId, $text, $keyboard->toArray());
    }

    private function renderEdit(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        InlineKeyboardBuilder $keyboard,
        ?string $notice,
        ?string $error,
    ): string {
        $this->editControls($context, $session, $keyboard);
        $keyboard->row()->button($this->trans($context, 'expense.history.edit.review'), $this->callbackData->forSession($session, 'review'));

        return $this->summary($context, $session, 'expense.history.edit.prompt', $notice, $error);
    }

    private function renderReview(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        InlineKeyboardBuilder $keyboard,
        ?string $notice,
        ?string $error,
    ): string {
        if (
            $this->sessionValidator->isReadyToSave($session)
            && $this->sessionValidator->canSaveConversion(
                $session,
                CurrencyCode::fromString($context->activeFamily->reportingCurrency),
            )
        ) {
            $keyboard->row()->button($this->trans($context, 'expense.history.edit.save'), $this->callbackData->forSession($session, 'save'));
        }
        $this->conversionPresentation->appendControls($context, $session, $keyboard);
        $keyboard->row()->button($this->trans($context, 'expense.history.edit.continue'), $this->callbackData->forSession($session, 'continue'));

        return $this->summary($context, $session, 'expense.history.edit.review_prompt', $notice, $error);
    }

    private function renderAmountMenu(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        InlineKeyboardBuilder $keyboard,
    ): string {
        $keyboard->row()->button($this->trans($context, 'expense.history.edit.enter_amount'), $this->callbackData->forSession($session, 'amount'));
        $keyboard->row()->button($this->trans($context, 'expense.history.edit.change_currency'), $this->callbackData->forSession($session, 'currencies'));
        $keyboard->row()->button($this->trans($context, 'expense.history.edit.back'), $this->callbackData->forSession($session, 'home'));

        return $this->screenText($context, 'expense.history.edit.amount_menu', parameters: [
            '%{amount}' => $this->escape($this->formatAmount($session->amount, $session->currency, $context->language)),
        ]);
    }

    private function renderInputPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        InlineKeyboardBuilder $keyboard,
        ?string $error,
    ): string {
        $action = match ($session->view) {
            ExpenseEditView::AMOUNT_INPUT => 'amount_menu',
            ExpenseEditView::ALLOCATION_AMOUNT => 'allocations',
            default => 'home',
        };
        $keyboard->row()->button($this->trans($context, 'expense.history.edit.back'), $this->callbackData->forSession($session, $action));
        $key = match ($session->view) {
            ExpenseEditView::AMOUNT_INPUT => 'expense.history.edit.amount_prompt',
            ExpenseEditView::DATE => 'expense.history.edit.date_prompt',
            ExpenseEditView::ALLOCATION_AMOUNT => 'expense.history.edit.allocation_amount_prompt',
            default => throw new UnexpectedValueException('The current edit view does not await text input.'),
        };

        return $this->screenText($context, $key, $error, ['%{currency}' => $session->currency]);
    }

    private function renderRatePrompt(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        InlineKeyboardBuilder $keyboard,
        ?string $error,
    ): string {
        $keyboard->row()->button($this->trans($context, 'expense.history.edit.back'), $this->callbackData->forSession($session, 'review'));
        $conversion = $session->conversionDraft;
        $parameters = [
            '%{source_currency}' => $session->currency,
            '%{target_currency}' => $context->activeFamily->reportingCurrency,
            '%{example_rate}' => '0.9234',
        ];
        if ($conversion?->automaticSnapshot !== null) {
            $parameters['%{example_rate}'] = (string) $conversion->automaticSnapshot->rateUsed;
        }

        return $this->screenText($context, 'expense.history.edit.rate_prompt', $error, $parameters);
    }

    private function summary(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        string $promptKey,
        ?string $notice,
        ?string $error,
    ): string {
        $lines = [
            $this->trans($context, 'expense.history.edit.header', [
                '%{family_name}' => $this->escape($context->activeFamily->name),
            ]),
            '',
            $this->trans($context, 'expense.history.edit.store_line', ['%{store}' => $this->escape($session->storeName)]),
            $this->trans($context, 'expense.history.edit.amount_line', [
                '%{amount}' => $this->escape($this->formatAmount($session->amount, $session->currency, $context->language)),
            ]),
            $this->trans($context, 'expense.history.edit.date_line', [
                '%{date}' => $this->formatDate($session->purchaseDate, $context),
            ]),
            $this->trans($context, 'expense.history.edit.categories_line'),
        ];
        foreach ($session->allocations as $allocation) {
            $name = $allocation->categoryName === null
                ? $this->trans($context, 'expense.history.edit.category_missing')
                : $this->escape($allocation->categoryName);
            $amount = $allocation->amount === null
                ? '—'
                : $this->escape($this->formatAmount($allocation->amount, $session->currency, $context->language));
            $lines[] = '• ' . $name . ' — ' . $amount;
        }
        if ($session->view === ExpenseEditView::REVIEW) {
            array_push($lines, ...$this->conversionPresentation->lines($context, $session));
        }
        $lines[] = '';
        $lines[] = $this->trans($context, $promptKey);
        if ($notice !== null) {
            $lines[] = '';
            $lines[] = $this->trans($context, $notice);
        }
        if ($error !== null) {
            $lines[] = '';
            $lines[] = $this->escape($error);
        }

        return implode("\n", $lines);
    }

    private function editControls(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        InlineKeyboardBuilder $keyboard,
    ): void {
        $keyboard->row()->button($this->trans($context, 'expense.history.edit.store'), $this->callbackData->forSession($session, 'store'))
            ->button($this->trans($context, 'expense.history.edit.amount'), $this->callbackData->forSession($session, 'amount_menu'));
        $keyboard->row()->button($this->trans($context, 'expense.history.edit.categories'), $this->callbackData->forSession($session, 'allocations'))
            ->button($this->trans($context, 'expense.history.edit.date'), $this->callbackData->forSession($session, 'date'));
    }


    private function formatDate(DateTimeImmutable $date, TelegramFamilyMemberContext $context): string
    {
        $formatter = new IntlDateFormatter(
            $context->language,
            IntlDateFormatter::MEDIUM,
            IntlDateFormatter::NONE,
            $context->activeFamily->timezone,
            IntlDateFormatter::GREGORIAN,
        );
        $formatted = $formatter->format($date);

        return $formatted === false ? $date->format('Y-m-d') : $formatted;
    }

    /** @param array<string, string> $parameters */
    private function screenText(
        TelegramFamilyMemberContext $context,
        string $key,
        ?string $error = null,
        array $parameters = [],
    ): string {
        $text = $this->trans($context, 'expense.history.edit.header', [
            '%{family_name}' => $this->escape($context->activeFamily->name),
        ]) . "\n\n" . $this->trans($context, $key, $parameters);

        return $error === null ? $text : $text . "\n\n" . $this->escape($error);
    }

    /** @param array<string, string> $parameters */
    private function trans(
        TelegramFamilyMemberContext $context,
        string $key,
        array $parameters = [],
    ): string {
        return $this->translator->trans($key, $parameters, null, $context->language);
    }

    private function formatAmount(string $amount, string $currency, string $locale): string
    {
        try {
            return $this->amountFormatter->format($amount, $currency, $locale);
        } catch (\Throwable) {
            return $amount . ' ' . $currency;
        }
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param array{inline_keyboard: list<list<array{text: string, callback_data?: string, url?: string}>>} $keyboard
     */
    private function renderCard(
        TelegramFamilyMemberContext $context,
        ?int $messageId,
        string $text,
        array $keyboard,
    ): int {
        if ($messageId !== null) {
            return $this->telegramClient->editMessageOrReplace(
                $context->chatId,
                $messageId,
                $text,
                $keyboard,
                $this->trans($context, 'expense.history.card_moved'),
            );
        }
        $response = $this->telegramClient->sendMessage($context->chatId, $text, $keyboard);
        $messageId = $response['result']['message_id'] ?? null;
        if (!is_int($messageId) && !(is_string($messageId) && ctype_digit($messageId))) {
            throw new UnexpectedValueException('Telegram did not return the edit message ID.');
        }

        return (int) $messageId;
    }
}
