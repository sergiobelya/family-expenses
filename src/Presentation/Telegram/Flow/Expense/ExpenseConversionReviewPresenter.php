<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Expense\Application\Conversion\ExpenseConversionCalculator;
use App\Expense\Application\Draft\ExpenseConversionLookupStatus;
use App\Expense\Application\Draft\ExpenseDraftStatus;
use App\Expense\Application\ExpenseConversionSnapshot;
use App\Expense\Domain\ValueObject\ExpenseConversionRateType;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseConversionReviewPresenter
{
    public function __construct(
        private ExpenseDraftCallbackData $callbackData,
        private TranslatorInterface $translator,
        private MoneyAmountFormatter $amountFormatter,
        private ?ExpenseConversionReviewAction $conversionReviewAction,
        private ExpenseConversionCalculator $conversionCalculator,
    ) {}

    public function review(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
    ): ExpenseDraftStepPresentation {
        if ($session->draft->status === ExpenseDraftStatus::ACTIVE) {
            $this->conversionReviewAction?->prepare($context, $session);
        }

        $prompt = $this->trans('expense.add.review.prompt', $context);
        $conversionText = $this->conversionText($context, $session);
        if ($conversionText !== '') {
            $prompt .= "\n" . $conversionText;
        }

        return new ExpenseDraftStepPresentation($prompt, $this->reviewButtons($context, $session));
    }

    public function ratePrompt(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
    ): ExpenseDraftStepPresentation {
        $buttons = [];
        if ($session->draft->conversionDraft?->automaticSnapshot !== null) {
            $buttons[] = $this->button($context, $session, 'expense.add.review.use_automatic_rate', CallbackActions::EXPENSE_RATE_USE_AUTOMATIC);
        }
        $buttons[] = $this->button($context, $session, 'expense.add.date_picker.back_to_review', CallbackActions::EXPENSE_BACK);

        $conversion = $session->draft->conversionDraft;
        $sourceCurrency = $session->draft->currency
            ?? (string) $context->activeFamily->getDefaultExpenseCurrency();
        $exampleRate = $conversion?->automaticSnapshot === null
            ? '0,9234'
            : (string) $conversion->automaticSnapshot->rateUsed;

        return new ExpenseDraftStepPresentation(
            $this->trans('expense.add.review.rate_prompt', $context, [
                '%{source_currency}' => $sourceCurrency,
                '%{target_currency}' => (string) $context->activeFamily->getReportingCurrency(),
                '%{example_rate}' => $exampleRate,
            ]),
            $buttons,
        );
    }

    /** @return list<array{text: string, callback: string}> */
    private function reviewButtons(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): array
    {
        $buttons = $this->conversionButtons($context, $session);
        $buttons[] = $this->button($context, $session, 'expense.add.review.edit_store', CallbackActions::EXPENSE_EDIT_STORE);
        $buttons[] = $this->button($context, $session, 'expense.add.review.edit_amount', CallbackActions::EXPENSE_EDIT_AMOUNT);
        $buttons[] = $this->button($context, $session, 'expense.add.review.edit_category', CallbackActions::EXPENSE_EDIT_CATEGORY);
        $buttons[] = $this->button($context, $session, 'expense.add.review.edit_date', CallbackActions::EXPENSE_EDIT_DATE);

        return $buttons;
    }

    /** @return list<array{text: string, callback: string}> */
    private function conversionButtons(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): array
    {
        $conversion = $session->draft->conversionDraft;
        $needsConversion = $this->needsConversion($context, $session);
        $canConfirm = !$needsConversion || ($conversion?->lookupStatus === ExpenseConversionLookupStatus::AVAILABLE
            && $conversion->selectedSnapshot() !== null);
        $buttons = $canConfirm
            ? [$this->button($context, $session, 'expense.add.review.confirm', CallbackActions::EXPENSE_CONFIRM)]
            : [];
        if ($this->canSkipConversion($needsConversion, $conversion?->lookupStatus)) {
            $buttons[] = $this->button(
                $context,
                $session,
                'expense.add.review.confirm_no_conversion',
                CallbackActions::EXPENSE_CONFIRM_NO_CONVERSION,
            );
        }
        if ($conversion?->lookupStatus === ExpenseConversionLookupStatus::TECHNICAL_FAILURE) {
            $buttons[] = $this->button(
                $context,
                $session,
                'expense.add.review.retry_rate',
                CallbackActions::EXPENSE_RATE_RETRY,
            );
        }
        if ($needsConversion) {
            $buttons[] = $this->button($context, $session, 'expense.add.review.edit_rate', CallbackActions::EXPENSE_EDIT_RATE);
        }

        return $buttons;
    }

    private function canSkipConversion(bool $needsConversion, ?ExpenseConversionLookupStatus $status): bool
    {
        return $needsConversion && in_array(
            $status,
            [ExpenseConversionLookupStatus::UNAVAILABLE, ExpenseConversionLookupStatus::TECHNICAL_FAILURE],
            true,
        );
    }

    private function needsConversion(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): bool
    {
        $currency = $session->draft->currency;
        return $currency !== null
            && !$context->activeFamily->getReportingCurrency()->equals(CurrencyCode::fromString($currency));
    }

    private function conversionText(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): string
    {
        $draft = $session->draft;
        if ($draft->currency === null || $draft->amount === null || !$this->needsConversion($context, $session)) {
            return '';
        }
        if ($draft->saveWithoutConversion) {
            return $this->trans('expense.add.review.conversion_saved_without', $context);
        }

        return $this->conversionStatusText($context, $session);
    }

    private function conversionStatusText(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): string
    {
        $conversion = $session->draft->conversionDraft;
        if ($conversion === null || $conversion->lookupStatus === ExpenseConversionLookupStatus::NOT_REQUESTED) {
            return $this->trans('expense.add.review.conversion_loading', $context);
        }
        if ($conversion->lookupStatus === ExpenseConversionLookupStatus::LOOKING_UP) {
            return $this->pendingText($context, $session, $conversion->selectedSnapshot());
        }

        if ($conversion->lookupStatus === ExpenseConversionLookupStatus::UNAVAILABLE) {
            return $this->trans('expense.add.review.conversion_none', $context);
        }
        if ($conversion->lookupStatus === ExpenseConversionLookupStatus::TECHNICAL_FAILURE) {
            return $this->trans('expense.add.review.conversion_technical_failure', $context);
        }
        if ($conversion->lookupStatus === ExpenseConversionLookupStatus::SETTINGS_CHANGED) {
            return $this->trans('expense.add.review.reporting_currency_changed', $context);
        }

        return $this->snapshotText($context, $session, $conversion->selectedSnapshot());
    }

    private function pendingText(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        ?ExpenseConversionSnapshot $snapshot,
    ): string {
        $loading = $this->trans('expense.add.review.conversion_loading', $context);
        if ($snapshot === null) {
            return $loading;
        }

        return $this->snapshotText($context, $session, $snapshot) . "\n" . $loading;
    }

    private function snapshotText(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        ?ExpenseConversionSnapshot $snapshot,
    ): string {
        if ($snapshot === null) {
            return $this->trans('expense.add.review.conversion_none', $context);
        }

        $draft = $session->draft;
        if ($draft->currency === null || $draft->amount === null) {
            return '';
        }
        $converted = $this->conversionCalculator->convert($draft->amount, CurrencyCode::fromString($draft->currency), $snapshot);
        $formatted = $this->amountFormatter->format(
            $converted->toDecimalString(),
            (string) $snapshot->targetCurrency,
            $context->language,
        );

        return $snapshot->rateType === ExpenseConversionRateType::MANUAL
            ? $this->manualSnapshotText($context, $snapshot, $formatted)
            : $this->automaticSnapshotText($context, $snapshot, $formatted);
    }

    private function manualSnapshotText(
        TelegramFamilyMemberContext $context,
        ExpenseConversionSnapshot $snapshot,
        string $converted,
    ): string {
        return $this->trans('expense.add.review.conversion_manual', $context, [
            '%{converted}' => $converted,
            '%{rate}' => (string) $snapshot->rateUsed,
            '%{rate_date}' => $snapshot->rateDate->format('Y-m-d'),
        ]);
    }

    private function automaticSnapshotText(
        TelegramFamilyMemberContext $context,
        ExpenseConversionSnapshot $snapshot,
        string $converted,
    ): string {
        $text = $this->trans('expense.add.review.conversion_ok', $context, [
            '%{converted}' => $converted,
            '%{rate}' => (string) $snapshot->rateUsed,
            '%{rate_date}' => $snapshot->rateDate->format('Y-m-d'),
            '%{provider}' => (string) $snapshot->provider,
        ]);
        if ($snapshot->providerFallbackUsed) {
            $text .= "\n" . $this->trans('expense.add.review.provider_fallback', $context, [
                '%{provider}' => $snapshot->requestedProvider ?? '',
            ]);
        }

        return $text;
    }

    /** @return array{text: string, callback: string} */
    private function button(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        string $translationKey,
        string $action,
    ): array {
        return [
            'text' => $this->trans($translationKey, $context),
            'callback' => $this->callbackData->forDraftSession($session, $action),
        ];
    }

    /** @param array<string, string|int|float> $parameters */
    private function trans(string $key, TelegramFamilyMemberContext $context, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, null, $context->language);
    }
}
