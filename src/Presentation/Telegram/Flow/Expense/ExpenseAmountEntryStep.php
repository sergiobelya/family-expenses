<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\Exception\InvalidValueException;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\ExceptionMapper\CoreExceptionMapper;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseAmountEntryStep implements AddExpenseStepInterface
{
    public function __construct(
        private AmountParser $amountParser,
        private CoreExceptionMapper $exceptionMapper,
        private ExpenseAmountScreen $screen,
        private ExpenseCurrencySelectionFlow $currencySelectionFlow,
        private ExpenseStorePickerScreen $storePickerScreen,
        private ExpenseDraftScreen $draftScreen,
        private ExpenseDraftCallbackData $callbackData,
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
        private ExpenseCategoryPickerScreen $categoryPickerScreen,
        private ExpenseSplitEditorScreen $splitScreen,
        private MoneyAmountFormatter $amountFormatter,
    ) {}

    #[\Override]
    public function supports(ExpenseDraftSession $draftSession): bool
    {
        return $draftSession->interaction->currentStep === ExpenseDraftStep::AMOUNT || $this->currencySelectionFlow->supports($draftSession);
    }

    #[\Override]
    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
    ): ExpenseDraftSession {
        if ($update->callbackData !== null) {
            return $this->handleCallback($update, $context, $draftSession);
        }

        return $this->handleTextInput($update, $context, $draftSession);
    }

    #[\Override]
    public function render(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?int $messageId,
        ?string $errorKey = null,
    ): int {
        return $this->currencySelectionFlow->supports($draftSession)
            ? $this->currencySelectionFlow->render($context, $draftSession, $messageId, $errorKey)
            : $this->screen->renderAmount($context, $draftSession, $messageId, $errorKey);
    }

    private function handleTextInput(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draft,
    ): ExpenseDraftSession {
        if ($this->currencySelectionFlow->handleTextInput($context, $draft, $update->text)) {
            return $draft;
        }

        if ($draft->interaction->currentStep === ExpenseDraftStep::AMOUNT && $update->text !== null) {
            return $this->handleAmountInput($update->updateId, $context, $draft, $update->text);
        }

        $this->draftScreen->showUnexpectedInput($context, $draft);

        return $draft;
    }

    private function handleAmountInput(
        int $updateId,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $rawAmount,
    ): ExpenseDraftSession {
        $currency = $draftSession->draft->currency ?? $context->activeFamily->defaultExpenseCurrency;
        try {
            $amount = $this->amountParser->parse($rawAmount, $currency);
        } catch (InvalidValueException $exception) {
            $message = $this->exceptionMapper->map($exception);
            $parameters = $message->getParameters();
            $parameters['%{currency}'] = $currency;
            $error = $this->translator->trans(
                $message->getMessage(),
                $parameters,
                null,
                $context->language,
            );
            $this->renderAmount($context, $draftSession, errorText: $error);

            return $draftSession;
        }

        $this->saveAmount($updateId, $context, $draftSession, $amount->toDecimalString(), $currency);

        return $draftSession;
    }

    private function saveAmount(
        int $updateId,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $amount,
        string $currency,
    ): void {
        if (count($draftSession->draft->categoryAllocations) === 1) {
            $allocation = $draftSession->draft->categoryAllocations[0];
            $draftSession->draft->setCategoryAllocations([
                new ExpenseAllocationData($allocation->categoryId, $amount),
            ], $draftSession->draft->categoryCustomized);
        }
        $hasSplit = count($draftSession->draft->categoryAllocations) > 1;
        $draftSession->draft->setAmount($amount, $currency);
        if ($hasSplit) {
            $this->showSplitTotalChanged($context, $draftSession, $amount, $currency);
            return;
        }

        $draftSession->interaction->setStep($this->returnStep($draftSession));
        $this->renderNextStep($updateId, $context, $draftSession);
    }

    private function showSplitTotalChanged(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $amount,
        string $currency,
    ): void {
        $draftSession->interaction->setStep(ExpenseDraftStep::SPLIT);
        $notice = $this->translator->trans('expense.add.split.total_changed', [
            '%{amount}' => $this->amountFormatter->formatNumber($amount, $currency, $context->language),
            '%{currency}' => $currency,
        ], null, $context->language);
        $draftSession->interaction->setCardMessage(
            $this->splitScreen->renderEditor($context, $draftSession, $draftSession->interaction->cardMessageId, notice: $notice),
        );
    }

    private function handleCallback(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draft,
    ): ExpenseDraftSession {
        $callbackQueryId = $update->callbackQueryId;
        $callback = $this->callbackData->parse($update->callbackData ?? '');
        if ($callbackQueryId === null || $callback === null) {
            return $draft;
        }

        if ($this->currencySelectionFlow->handleCallback($callbackQueryId, $callback['action'], $context, $draft)) {
            return $draft;
        }

        return $this->dispatchCallback($update->updateId, $callbackQueryId, $callback['action'], $context, $draft);
    }

    private function dispatchCallback(
        int $updateId,
        string $callbackQueryId,
        string $action,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draft,
    ): ExpenseDraftSession {
        if ($this->handleAmountNavigationCallback($updateId, $callbackQueryId, $action, $context, $draft)) {
            return $draft;
        }

        $this->answerCallback($callbackQueryId);

        return $draft;
    }

    private function handleAmountNavigationCallback(
        int $updateId,
        string $callbackQueryId,
        string $action,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draft,
    ): bool {
        if ($action === CallbackActions::EXPENSE_AMOUNT_CONTINUE_ACTION) {
            $this->continueFromAmountStep($updateId, $callbackQueryId, $context, $draft);
            return true;
        }

        if (
            $action === CallbackActions::EXPENSE_AMOUNT_BACK_ACTION
            || $action === CallbackActions::EXPENSE_AMOUNT_BACK_REVIEW_ACTION
        ) {
            $this->returnFromAmountStep($updateId, $callbackQueryId, $action, $context, $draft);
            return true;
        }

        return false;
    }

    private function continueFromAmountStep(
        int $updateId,
        string $callbackQueryId,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draft,
    ): void {
        $this->answerCallback($callbackQueryId);
        $currency = $draft->draft->currency ?? $context->activeFamily->defaultExpenseCurrency;
        if (
            $draft->draft->amount === null
            || $this->amountParser->exceedsCurrencyPrecision($draft->draft->amount, $currency)
        ) {
            $this->renderAmount($context, $draft);

            return;
        }

        $draft->interaction->setStep($this->returnStep($draft));
        $this->renderNextStep($updateId, $context, $draft);
    }

    private function returnFromAmountStep(
        int $updateId,
        string $callbackQueryId,
        string $action,
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
    ): void {
        $this->answerCallback($callbackQueryId);
        $isReviewBack = $action === CallbackActions::EXPENSE_AMOUNT_BACK_REVIEW_ACTION;
        $session->interaction->setStep($isReviewBack ? ExpenseDraftStep::REVIEW : ExpenseDraftStep::STORE);
        if (!$isReviewBack) {
            $messageId = $this->storePickerScreen->renderList($context, $session, $session->interaction->cardMessageId);
            $session->interaction->setCardMessage($messageId);
        } else {
            $messageId = $this->draftScreen->renderReviewSummary(
                $context,
                $session,
                $session->interaction->cardMessageId,
                updateId: $updateId,
            );
            $session->interaction->setCardMessage($messageId);
        }
    }

    private function renderAmount(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        ?string $errorText = null,
        ?string $notice = null,
    ): void {
        $messageId = $this->screen->renderAmount(
            $context,
            $draftSession,
            $draftSession->interaction->cardMessageId,
            errorText: $errorText,
            notice: $notice,
        );
        $draftSession->interaction->setCardMessage($messageId);
    }

    private function renderNextStep(int $updateId, TelegramFamilyMemberContext $context, ExpenseDraftSession $session): void
    {
        $messageId = match ($session->interaction->currentStep) {
            ExpenseDraftStep::STORE => $this->storePickerScreen->renderList($context, $session, $session->interaction->cardMessageId),
            ExpenseDraftStep::CATEGORY => $this->categoryPickerScreen->render($context, $session, $session->interaction->cardMessageId),
            ExpenseDraftStep::REVIEW => $this->draftScreen->renderReviewSummary(
                $context,
                $session,
                $session->interaction->cardMessageId,
                updateId: $updateId,
            ),
            default => $session->interaction->cardMessageId ?? throw new \LogicException(
                sprintf('No renderer is available for expense draft step "%s".', $session->interaction->currentStep->value),
            ),
        };
        $session->interaction->setCardMessage($messageId);
    }

    private function returnStep(ExpenseDraftSession $draftSession): ExpenseDraftStep
    {
        if ($draftSession->interaction->returnStep === null || $draftSession->interaction->returnStep === '') {
            return ExpenseDraftStep::CATEGORY;
        }

        return ExpenseDraftStep::tryFrom($draftSession->interaction->returnStep) ?? ExpenseDraftStep::CATEGORY;
    }

    private function answerCallback(string $callbackQueryId): void
    {
        $this->telegramClient->answerCallbackQuery($callbackQueryId);
    }
}
