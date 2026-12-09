<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Presentation\Telegram\CallbackActions;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Expense\Application\Conversion\ExpenseConversionCalculator;
use App\Expense\Domain\ValueObject\ExpenseConversionRateType;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseSaveScreen
{
    public function __construct(
        private ExpenseDraftScreen $draftScreen,
        private ExpenseDraftCallbackData $callbackData,
        private ExpenseCardRenderer $cardRenderer,
        private MoneyAmountFormatter $amountFormatter,
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
    ) {}

    public function showSaveUnknown(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): int
    {
        return $this->draftScreen->renderFlowStep(
            context: $context,
            session: $session,
            messageId: $session->interaction->cardMessageId,
            prompt: $this->trans('expense.add.save.error', $context),
            buttons: [
                ['text' => $this->trans('expense.add.save.retry', $context), 'callback' => $this->callbackData->forDraftSession($session, CallbackActions::EXPENSE_RETRY_ACTION)],
                ['text' => $this->trans('expense.add.save.review_draft', $context), 'callback' => $this->callbackData->forDraftSession($session, CallbackActions::EXPENSE_REVIEW_DRAFT_ACTION)],
                ['text' => $this->trans('common.cancel', $context), 'callback' => $this->callbackData->forDraftSession($session, CallbackActions::EXPENSE_CANCEL)],
            ],
        );
    }

    public function renderUnknownReview(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): int
    {
        return $this->draftScreen->renderFlowStep(
            context: $context,
            session: $session,
            messageId: $session->interaction->cardMessageId,
            prompt: $this->trans('expense.add.review.prompt', $context),
            buttons: [
                ['text' => $this->trans('expense.add.save.retry', $context), 'callback' => $this->callbackData->forDraftSession($session, CallbackActions::EXPENSE_RETRY_ACTION)],
                ['text' => $this->trans('common.cancel', $context), 'callback' => $this->callbackData->forDraftSession($session, CallbackActions::EXPENSE_CANCEL)],
            ],
        );
    }

    public function renderCancelConfirmation(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): int
    {
        return $this->draftScreen->renderFlowStep(
            context: $context,
            session: $session,
            messageId: $session->interaction->cardMessageId,
            prompt: $this->trans('expense.add.cancel.confirm', $context),
            buttons: [
                ['text' => $this->trans('expense.add.cancel.yes', $context), 'callback' => $this->callbackData->forDraftSession($session, CallbackActions::EXPENSE_CANCEL_YES)],
                ['text' => $this->trans('expense.add.cancel.no', $context), 'callback' => $this->callbackData->forDraftSession($session, CallbackActions::EXPENSE_CANCEL_NO)],
            ],
        );
    }

    public function renderSuccess(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): int
    {
        $draft = $session->draft;
        $amount = $draft->amount === null || $draft->currency === null
            ? ''
            : $this->amountFormatter->format($draft->amount, $draft->currency, $context->language);
        $categoryNames = $this->draftScreen->categoryNames($context);
        $categories = [];
        foreach ($draft->categoryAllocations as $allocation) {
            $categories[] = $categoryNames[$allocation->categoryId->toRfc4122()] ?? $this->trans('expense.add.category.unavailable_generic', $context);
        }
        $body = $this->trans('expense.add.success.body', $context, [
            '%{store_name}' => $this->draftScreen->expenseStoreName($context, $session) ?? '',
            '%{amount}' => $amount,
            '%{currency}' => $draft->currency ?? '',
            '%{category_summary}' => implode(', ', $categories),
            '%{date}' => $this->cardRenderer->formatDate(
                $draft->purchaseDate,
                (string) $context->activeFamily->getTimezone(),
                $context->language,
            ),
        ]);
        $conversionSummary = $this->conversionSummary($context, $session);
        if ($conversionSummary !== '') {
            $body .= "\n" . $conversionSummary;
        }

        return $this->cardRenderer->render(
            chatId: $context->chatId,
            messageId: $session->interaction->cardMessageId,
            text: $this->trans('expense.add.success.title', $context) . "\n" . $body,
            buttons: [[
                'text' => $this->trans('expense.add.success.add_another', $context),
                'callback' => $this->callbackData->forDraftSession($session, CallbackActions::EXPENSE_ADD_ANOTHER_ACTION),
                'row' => 0,
            ], [
                'text' => $this->trans('expense.add.success.open_expense', $context),
                'callback' => $this->callbackData->forDraftSession($session, CallbackActions::EXPENSE_OPEN_EXPENSE),
                'row' => 1,
            ]],
        );
    }

    private function conversionSummary(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): string
    {
        $draft = $session->draft;
        if ($draft->currency === null || $draft->amount === null) {
            return '';
        }

        $sourceCurrency = CurrencyCode::fromString($draft->currency);
        $targetCurrency = $context->activeFamily->getReportingCurrency();
        if ($sourceCurrency->equals($targetCurrency)) {
            return '';
        }

        $snapshot = $draft->conversionDraft?->selectedSnapshot();
        if ($snapshot === null) {
            return $this->trans('expense.add.success.conversion_none', $context);
        }

        $converted = (new ExpenseConversionCalculator())->convert($draft->amount, $sourceCurrency, $snapshot);
        $convertedAmount = $this->amountFormatter->format(
            $converted->toDecimalString(),
            (string) $targetCurrency,
            $context->language,
        );
        if ($snapshot->rateType === ExpenseConversionRateType::MANUAL) {
            return $this->trans('expense.add.success.conversion_manual', $context, [
                '%{converted}' => $convertedAmount,
                '%{reporting_currency}' => (string) $targetCurrency,
                '%{rate}' => (string) $snapshot->rateUsed,
            ]);
        }

        $parameters = [
            '%{converted}' => $convertedAmount,
            '%{reporting_currency}' => (string) $targetCurrency,
            '%{source}' => $snapshot->provider ?? '',
            '%{rate_date}' => $snapshot->rateDate->format('Y-m-d'),
        ];
        if ($snapshot->providerFallbackUsed) {
            $parameters['%{configured_provider}'] = $snapshot->requestedProvider ?? '';
            return $this->trans('expense.add.success.conversion_fallback', $context, $parameters);
        }

        return $this->trans('expense.add.success.conversion_ok', $context, $parameters);
    }

    public function showCancelDone(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): int
    {
        return $this->cardRenderer->render(
            $context->chatId,
            $session->interaction->cardMessageId,
            $this->trans('expense.add.cancel.done', $context),
            [],
        );
    }

    public function showMembershipLost(TelegramFamilyMemberContext $context): void
    {
        $this->telegramClient->sendMessage($context->chatId, $this->trans('expense.add.membership.lost', $context));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function trans(string $key, TelegramFamilyMemberContext $context, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, null, $context->language);
    }
}
