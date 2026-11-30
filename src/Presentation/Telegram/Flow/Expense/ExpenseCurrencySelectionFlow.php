<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseCurrencySelectionFlow
{
    public function __construct(
        private ExpenseAmountScreen $screen,
        private MoneyAmountFormatter $amountFormatter,
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
    ) {}

    public function supports(ExpenseDraftSession $draftSession): bool
    {
        return in_array(
            $draftSession->interaction->currentStep,
            [ExpenseDraftStep::CURRENCY_LIST, ExpenseDraftStep::CURRENCY_SEARCH],
            true,
        );
    }

    public function render(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?int $messageId,
        ?string $errorKey = null,
    ): int {
        return match ($draftSession->interaction->currentStep) {
            ExpenseDraftStep::CURRENCY_LIST => $this->screen->renderCurrencyList($context, $draftSession, $messageId, $errorKey),
            ExpenseDraftStep::CURRENCY_SEARCH => $this->screen->renderCurrencySearch($context, $draftSession, $messageId, $errorKey),
            default => throw new \LogicException('The draft is not in a currency selection step.'),
        };
    }

    public function handleTextInput(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?string $text,
    ): bool {
        if (!in_array($draftSession->interaction->currentStep, [ExpenseDraftStep::CURRENCY_LIST, ExpenseDraftStep::CURRENCY_SEARCH], true) || $text === null) {
            return false;
        }

        if ($draftSession->interaction->currentStep === ExpenseDraftStep::CURRENCY_LIST) {
            $draftSession->interaction->setStep(
                ExpenseDraftStep::CURRENCY_SEARCH,
                'currency_search',
                $draftSession->interaction->returnStep,
            );
        }

        $query = trim($text);
        $draftSession->interaction->setCurrencySearchQuery($query === '' ? null : $query);
        $errorKey = $query === '' ? 'expense.add.currency.search.empty' : null;
        $this->renderCurrencySearch($context, $draftSession, $errorKey);

        return true;
    }

    public function handleCallback(
        string $callbackQueryId,
        string $action,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
    ): bool {
        if ($this->handleCurrencySelectionCallback($callbackQueryId, $action, $context, $draftSession)) {
            return true;
        }

        if ($this->handleCurrencyListCallback($callbackQueryId, $action, $context, $draftSession)) {
            return true;
        }

        return $this->handleCurrencyBackCallback($callbackQueryId, $action, $context, $draftSession);
    }

    private function handleCurrencySelectionCallback(
        string $callbackQueryId,
        string $action,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
    ): bool {
        foreach ([
            CallbackActions::EXPENSE_AMOUNT_CURRENCY_ACTION_PREFIX,
            CallbackActions::EXPENSE_CURRENCY_SELECT_ACTION_PREFIX,
        ] as $prefix) {
            if (str_starts_with($action, $prefix)) {
                $this->selectCurrency($callbackQueryId, $context, $draftSession, substr($action, strlen($prefix)));

                return true;
            }
        }

        return false;
    }

    private function handleCurrencyListCallback(
        string $callbackQueryId,
        string $action,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
    ): bool {
        if ($action === CallbackActions::EXPENSE_AMOUNT_MORE_CURRENCIES_ACTION) {
            $this->showCurrencyList($callbackQueryId, $context, $draftSession);

            return true;
        }

        if (str_starts_with($action, CallbackActions::EXPENSE_CURRENCY_PAGE_ACTION_PREFIX)) {
            $this->handleCurrencyPage($callbackQueryId, $action, $context, $draftSession);

            return true;
        }

        if ($action === CallbackActions::EXPENSE_CURRENCY_SEARCH_ACTION) {
            $this->openCurrencySearch($callbackQueryId, $context, $draftSession);

            return true;
        }

        return false;
    }

    private function handleCurrencyBackCallback(
        string $callbackQueryId,
        string $action,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
    ): bool {
        if ($action === CallbackActions::EXPENSE_CURRENCY_SEARCH_BACK_ACTION) {
            $this->showCurrencyList($callbackQueryId, $context, $draftSession);

            return true;
        }

        if ($action === CallbackActions::EXPENSE_CURRENCY_BACK_ACTION) {
            $this->returnToAmount($callbackQueryId, $context, $draftSession);

            return true;
        }

        return false;
    }

    private function showCurrencyList(
        string $callbackQueryId,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
    ): void {
        $this->answerCallback($callbackQueryId);
        $returnStep = $draftSession->interaction->returnStep;
        $draftSession->interaction->setCurrencySearchQuery(null);
        $draftSession->interaction->setCurrencyPage(0);
        $draftSession->interaction->setStep(ExpenseDraftStep::CURRENCY_LIST, null, $returnStep);
        $this->renderCurrencyList($context, $draftSession);
    }

    private function handleCurrencyPage(
        string $callbackQueryId,
        string $action,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
    ): void {
        $this->answerCallback($callbackQueryId);
        $page = substr($action, strlen(CallbackActions::EXPENSE_CURRENCY_PAGE_ACTION_PREFIX));
        if (ctype_digit($page)) {
            $draftSession->interaction->setCurrencyPage((int) $page);
            $this->renderCurrencyList($context, $draftSession);
        }
    }

    private function openCurrencySearch(
        string $callbackQueryId,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
    ): void {
        $this->answerCallback($callbackQueryId);
        $returnStep = $draftSession->interaction->returnStep;
        $draftSession->interaction->setCurrencySearchQuery(null);
        $draftSession->interaction->setStep(ExpenseDraftStep::CURRENCY_SEARCH, 'currency_search', $returnStep);
        $this->renderCurrencySearch($context, $draftSession);
    }

    private function returnToAmount(
        string $callbackQueryId,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
    ): void {
        $this->answerCallback($callbackQueryId);
        $returnStep = $draftSession->interaction->returnStep;
        $draftSession->interaction->setCurrencySearchQuery(null);
        $draftSession->interaction->setCurrencyPage(0);
        $draftSession->interaction->setStep(
            ExpenseDraftStep::AMOUNT,
            $draftSession->draft->amount === null ? 'amount' : null,
            $returnStep,
        );
        $this->renderAmount($context, $draftSession);
    }

    private function selectCurrency(
        string $callbackQueryId,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $code,
    ): void {
        try {
            $currency = CurrencyCode::fromString($code);
        } catch (InvalidValueException) {
            $this->answerCallback($callbackQueryId);

            return;
        }

        $this->answerCallback($callbackQueryId);
        $selectedCurrency = (string) ($draftSession->draft->currency ?? $context->activeFamily->getDefaultExpenseCurrency());
        if ($selectedCurrency === (string) $currency && $draftSession->interaction->currentStep === ExpenseDraftStep::AMOUNT) {
            return;
        }

        $notice = $this->applyCurrencySelection($context, $draftSession, $currency, $selectedCurrency);
        $this->renderAmount($context, $draftSession, $notice);
    }

    private function applyCurrencySelection(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        CurrencyCode $currency,
        string $selectedCurrency,
    ): ?string {
        $returnStep = $draftSession->interaction->returnStep;
        $draftSession->draft->setCurrency((string) $currency);
        $draftSession->interaction->setCurrencySearchQuery(null);
        $draftSession->interaction->setCurrencyPage(0);
        $draftSession->interaction->setStep(
            ExpenseDraftStep::AMOUNT,
            $draftSession->draft->amount === null ? 'amount' : null,
            $returnStep,
        );

        if ($draftSession->draft->amount === null || $selectedCurrency === (string) $currency) {
            return null;
        }

        return $this->translator->trans('expense.add.currency.changed_keep_amount', [
            '%{currency}' => (string) $currency,
            '%{amount}' => $this->amountFormatter->formatNumber(
                $draftSession->draft->amount,
                (string) $currency,
                $context->language,
            ),
        ], null, $context->language);
    }

    private function renderCurrencyList(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): void
    {
        $messageId = $this->screen->renderCurrencyList($context, $session, $session->interaction->cardMessageId);
        $session->interaction->setCardMessage($messageId);
    }

    private function renderCurrencySearch(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?string $errorKey = null,
    ): void {
        $messageId = $this->screen->renderCurrencySearch(
            $context,
            $draftSession,
            $draftSession->interaction->cardMessageId,
            $errorKey,
        );
        $draftSession->interaction->setCardMessage($messageId);
    }

    private function renderAmount(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?string $notice = null,
    ): void {
        $messageId = $this->screen->renderAmount(
            $context,
            $draftSession,
            $draftSession->interaction->cardMessageId,
            notice: $notice,
        );
        $draftSession->interaction->setCardMessage($messageId);
    }

    private function answerCallback(string $callbackQueryId): void
    {
        $this->telegramClient->answerCallbackQuery($callbackQueryId);
    }
}
