<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Expense\Application\Conversion\ExpenseConversionCalculator;
use App\Expense\Application\Draft\ExpenseConversionLookupStatus;
use App\Expense\Application\ExpenseConversionSnapshot;
use App\Expense\Domain\ValueObject\ExpenseConversionRateType;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use DateTimeImmutable;
use IntlDateFormatter;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseEditConversionPresentation
{
    public function __construct(
        private ExpenseEditCallbackData $callbackData,
        private ExpenseConversionCalculator $calculator,
        private MoneyAmountFormatter $amountFormatter,
        private TranslatorInterface $translator,
    ) {}

    /** @return list<string> */
    public function lines(TelegramFamilyMemberContext $context, ExpenseEditSession $session): array
    {
        if ($session->currency === (string) $context->activeFamily->getReportingCurrency()) {
            return [];
        }
        if ($session->saveWithoutConversion) {
            return [$this->trans($context, 'expense.history.edit.conversion_not_saved')];
        }

        $conversion = $session->conversionDraft;
        if ($conversion === null || $conversion->lookupStatus === ExpenseConversionLookupStatus::LOOKING_UP) {
            return [$this->trans($context, 'expense.history.edit.conversion_loading')];
        }
        if ($conversion->lookupStatus === ExpenseConversionLookupStatus::UNAVAILABLE) {
            return [$this->trans($context, 'expense.history.edit.conversion_unavailable')];
        }
        if ($conversion->lookupStatus === ExpenseConversionLookupStatus::TECHNICAL_FAILURE) {
            return [$this->trans($context, 'expense.history.edit.conversion_failed')];
        }
        if ($conversion->lookupStatus === ExpenseConversionLookupStatus::SETTINGS_CHANGED) {
            return [$this->trans($context, 'expense.history.edit.conversion_settings_changed')];
        }

        $snapshot = $conversion->selectedSnapshot();

        return $snapshot === null ? [] : $this->selectedConversionLines($context, $session, $snapshot);
    }

    public function appendControls(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        InlineKeyboardBuilder $keyboard,
    ): void {
        if ($session->currency === (string) $context->activeFamily->getReportingCurrency()) {
            return;
        }

        $keyboard->row()->button(
            $this->trans($context, 'expense.history.edit.enter_rate'),
            $this->callbackData->forSession($session, 'manual_rate'),
        );
        $conversion = $session->conversionDraft;
        if ($conversion === null) {
            return;
        }
        if ($conversion->selectedRateType === ExpenseConversionRateType::MANUAL && $conversion->automaticSnapshot !== null) {
            $keyboard->row()->button(
                $this->trans($context, 'expense.history.edit.use_automatic'),
                $this->callbackData->forSession($session, 'use_automatic'),
            );
        }
        if ($conversion->lookupStatus === ExpenseConversionLookupStatus::TECHNICAL_FAILURE) {
            $keyboard->row()->button(
                $this->trans($context, 'expense.history.edit.retry_rate'),
                $this->callbackData->forSession($session, 'retry_rate'),
            );
        }
        if (in_array($conversion->lookupStatus, [
            ExpenseConversionLookupStatus::UNAVAILABLE,
            ExpenseConversionLookupStatus::TECHNICAL_FAILURE,
        ], true)) {
            $keyboard->row()->button(
                $this->trans($context, 'expense.history.edit.save_without_conversion'),
                $this->callbackData->forSession($session, 'no_conversion'),
            );
        }
    }

    /** @return list<string> */
    private function selectedConversionLines(
        TelegramFamilyMemberContext $context,
        ExpenseEditSession $session,
        ExpenseConversionSnapshot $snapshot,
    ): array {
        $converted = $this->calculator->convert(
            $session->amount,
            CurrencyCode::fromString($session->currency),
            $snapshot,
        );
        $formatted = $this->amountFormatter->format(
            $converted->toDecimalString(),
            (string) $snapshot->targetCurrency,
            $context->language,
        );
        $rate = $this->amountFormatter->formatNumber((string) $snapshot->rateUsed, (string) $snapshot->targetCurrency, $context->language);
        $rateDate = $this->formatDate($snapshot->rateDate, $context);
        $key = $snapshot->rateType === ExpenseConversionRateType::AUTOMATIC
            ? 'expense.history.edit.conversion_automatic'
            : 'expense.history.edit.conversion_manual';
        $parameters = [
            '%{amount}' => $this->escape($formatted),
            '%{rate}' => $this->escape($rate),
            '%{rate_date}' => $this->escape($rateDate),
        ];
        if ($snapshot->rateType === ExpenseConversionRateType::AUTOMATIC) {
            $parameters['%{provider}'] = $this->escape($snapshot->provider ?? '');
        }
        $lines = [$this->trans($context, $key, $parameters)];
        if ($snapshot->providerFallbackUsed) {
            $lines[] = $this->trans($context, 'expense.history.edit.provider_fallback', [
                '%{provider}' => $this->escape(strtoupper($snapshot->requestedProvider ?? '')),
            ]);
        }

        return $lines;
    }

    private function formatDate(DateTimeImmutable $date, TelegramFamilyMemberContext $context): string
    {
        $formatter = new IntlDateFormatter(
            $context->language,
            IntlDateFormatter::MEDIUM,
            IntlDateFormatter::NONE,
            (string) $context->activeFamily->getTimezone(),
            IntlDateFormatter::GREGORIAN,
        );
        $formatted = $formatter->format($date);

        return $formatted === false ? $date->format('Y-m-d') : $formatted;
    }

    /** @param array<string, string> $parameters */
    private function trans(TelegramFamilyMemberContext $context, string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, null, $context->language);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
