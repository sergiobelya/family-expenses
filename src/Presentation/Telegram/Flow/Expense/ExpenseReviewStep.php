<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Expense\Application\Draft\ExpenseDraftStatus;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use DateTimeImmutable;
use DateTimeZone;

final readonly class ExpenseReviewStep implements AddExpenseStepInterface
{
    public function __construct(
        private ExpenseDraftScreen $screen,
        private ExpenseDraftCallbackData $callbackData,
        private TelegramApiClientInterface $telegramClient,
        private DateParser $dateParser,
        private ExpenseStorePickerScreen $storeScreen,
        private ExpenseAmountScreen $amountScreen,
        private ExpenseCategoryPickerScreen $categoryScreen,
        private ExpenseDraftSaveAction $saveAction,
        private ExpenseDraftCancelAction $cancelAction,
        private ExpenseSaveScreen $saveScreen,
    ) {}

    #[\Override]
    public function supports(ExpenseDraftSession $draftSession): bool
    {
        return in_array(
            $draftSession->interaction->currentStep,
            [ExpenseDraftStep::REVIEW, ExpenseDraftStep::DATE, ExpenseDraftStep::CANCEL_CONFIRM],
            true,
        );
    }

    #[\Override]
    public function handle(TelegramUpdate $update, TelegramFamilyMemberContext $context, ExpenseDraftSession $draftSession): ExpenseDraftSession
    {
        if ($draftSession->interaction->currentStep === ExpenseDraftStep::DATE && $draftSession->interaction->awaitingInput === 'date' && $update->text !== null) {
            return $this->handleDateText($context, $draftSession, $update->text);
        }
        $callback = $this->callbackData->parse($update->callbackData ?? '');
        if ($callback === null) {
            $this->screen->showUnexpectedInput($context, $draftSession);
            return $draftSession;
        }
        if ($update->callbackQueryId !== null) {
            $this->telegramClient->answerCallbackQuery($update->callbackQueryId);
        }
        $action = $callback['action'];
        if ($draftSession->interaction->currentStep === ExpenseDraftStep::CANCEL_CONFIRM) {
            $this->cancelAction->handle($context, $draftSession, $action);
        } elseif ($draftSession->interaction->currentStep === ExpenseDraftStep::DATE) {
            $this->handleDateAction($context, $draftSession, $action);
        } elseif ($draftSession->draft->status === ExpenseDraftStatus::SAVE_UNKNOWN) {
            $this->handleUnknownAction($context, $draftSession, $action);
        } else {
            $this->handleReviewAction($context, $draftSession, $action);
        }

        return $draftSession;
    }

    #[\Override]
    public function render(TelegramFamilyMemberContext $context, ExpenseDraftSession $draftSession, ?int $messageId, ?string $errorKey = null): int
    {
        return $draftSession->interaction->currentStep === ExpenseDraftStep::DATE
            ? $this->screen->renderDatePrompt($context, $draftSession, $messageId, $errorKey)
            : $this->screen->renderReviewSummary($context, $draftSession, $messageId);
    }

    private function handleUnknownAction(TelegramFamilyMemberContext $context, ExpenseDraftSession $session, string $action): void
    {
        if ($action === CallbackActions::EXPENSE_RETRY_ACTION) {
            $this->saveAction->save($context, $session);
        } elseif ($action === CallbackActions::EXPENSE_REVIEW_DRAFT_ACTION) {
            $this->saveScreen->renderUnknownReview($context, $session);
        } elseif ($action === CallbackActions::EXPENSE_CANCEL) {
            $this->cancelAction->request($context, $session);
        } else {
            $this->saveScreen->showSaveUnknown($context, $session);
        }
    }

    private function handleReviewAction(TelegramFamilyMemberContext $context, ExpenseDraftSession $session, string $action): void
    {
        if ($action === CallbackActions::EXPENSE_EDIT_DATE) {
            $session->interaction->setStep(ExpenseDraftStep::DATE);
            $this->screen->renderDatePrompt($context, $session, $session->interaction->cardMessageId);
        } elseif ($action === CallbackActions::EXPENSE_EDIT_STORE) {
            $session->interaction->setStep(ExpenseDraftStep::STORE, returnStep: 'review');
            $session->interaction->setCardMessage($this->storeScreen->renderList($context, $session, $session->interaction->cardMessageId));
        } elseif ($action === CallbackActions::EXPENSE_EDIT_AMOUNT) {
            $session->interaction->setStep(ExpenseDraftStep::AMOUNT, returnStep: 'review');
            $session->interaction->setCardMessage($this->amountScreen->renderAmount($context, $session, $session->interaction->cardMessageId));
        } elseif ($action === CallbackActions::EXPENSE_EDIT_CATEGORY) {
            $session->interaction->setStep(ExpenseDraftStep::CATEGORY, returnStep: 'review');
            $session->interaction->setCardMessage($this->categoryScreen->render($context, $session, $session->interaction->cardMessageId));
        } elseif ($action === CallbackActions::EXPENSE_CONFIRM || $action === CallbackActions::EXPENSE_CONFIRM_NO_CONVERSION) {
            $this->saveAction->save($context, $session);
        } else {
            $this->screen->renderReviewSummary($context, $session, $session->interaction->cardMessageId);
        }
    }

    private function handleDateAction(TelegramFamilyMemberContext $context, ExpenseDraftSession $session, string $action): void
    {
        if (preg_match('/^m:(\d{6})$/D', $action, $matches) === 1) {
            $session->interaction->setStep(ExpenseDraftStep::DATE, returnStep: 'date:' . $matches[1]);
            $this->screen->renderDatePrompt($context, $session, $session->interaction->cardMessageId);
            return;
        }
        if (preg_match('/^d:(\d{8})$/D', $action, $matches) === 1) {
            $this->selectCalendarDate($context, $session, $matches[1]);
            return;
        }
        if ($action === CallbackActions::EXPENSE_BACK) {
            $session->interaction->setStep(ExpenseDraftStep::REVIEW);
            $this->screen->renderReviewSummary($context, $session, $session->interaction->cardMessageId);
            return;
        }
        if ($action === CallbackActions::EXPENSE_DATE_TYPE) {
            $session->interaction->setStep(ExpenseDraftStep::DATE, 'date');
            $this->screen->renderDatePrompt($context, $session, $session->interaction->cardMessageId);
            return;
        }
        $this->selectShortcutDate($context, $session, $action);
    }

    private function selectCalendarDate(TelegramFamilyMemberContext $context, ExpenseDraftSession $session, string $value): void
    {
        $timezone = $context->activeFamily->getTimezone()->toDateTimeZone();
        $date = DateTimeImmutable::createFromFormat('!Ymd', $value, $timezone);
        if ($date === false || $date->format('Ymd') !== $value || $date > new DateTimeImmutable('today', $timezone) || $date < new DateTimeImmutable('2020-01-01', $timezone)) {
            return;
        }

        $session->draft->setPurchaseDate($date);
        $session->interaction->setStep(ExpenseDraftStep::REVIEW);
        $this->screen->renderReviewSummary($context, $session, $session->interaction->cardMessageId);
    }

    private function selectShortcutDate(TelegramFamilyMemberContext $context, ExpenseDraftSession $session, string $action): void
    {
        $timezone = $context->activeFamily->getTimezone()->toDateTimeZone();
        $date = match ($action) {
            CallbackActions::EXPENSE_DATE_TODAY => new DateTimeImmutable('today', $timezone),
            CallbackActions::EXPENSE_DATE_YESTERDAY => new DateTimeImmutable('yesterday', $timezone),
            default => null,
        };
        if ($date !== null) {
            $session->draft->setPurchaseDate($date);
            $session->interaction->setStep(ExpenseDraftStep::REVIEW);
            $this->screen->renderReviewSummary($context, $session, $session->interaction->cardMessageId);
        }
    }

    private function handleDateText(TelegramFamilyMemberContext $context, ExpenseDraftSession $session, string $text): ExpenseDraftSession
    {
        $result = $this->dateParser->parse($text, $context->activeFamily->getTimezone()->toDateTimeZone());
        if (isset($result['error'])) {
            $this->screen->renderDatePrompt($context, $session, $session->interaction->cardMessageId, 'expense.add.' . $result['error']);
            return $session;
        }
        $session->draft->setPurchaseDate($result['date']);
        $session->interaction->setStep(ExpenseDraftStep::REVIEW);
        $this->screen->renderReviewSummary($context, $session, $session->interaction->cardMessageId);
        return $session;
    }
}
