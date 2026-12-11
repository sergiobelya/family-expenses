<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\Timezone;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseEditHandler implements ExpenseEditHandlerInterface
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private ExpenseDetailsPresenter $detailsPresenter,
        private ExpenseEditSessionPresenter $sessionPresenter,
        private ExpenseEditCallbackHandler $callbackHandler,
        private ExpenseEditTextHandler $textHandler,
        private ExpenseEditCallbackData $callbackData,
        private TranslatorInterface $translator,
    ) {}

    #[\Override]
    public function start(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseId $expenseId,
        ?ExpenseHistoryInteractionState $state,
    ): void {
        if (
            $update->callbackQueryId === null
            || $state === null
            || $state->view !== ExpenseHistoryView::PAGE
            || $state->editSession !== null
            || !$state->containsExpense($expenseId)
            || !$this->stateMatchesUpdate($state, $context, $update)
        ) {
            $this->answer($update, $context, 'expense.history.edit.stale', true);
            return;
        }

        $details = $this->detailsPresenter->getDetails($context, $expenseId);
        if ($details === null) {
            $this->answer($update, $context, 'expense.history.unavailable', true);
            $this->sessionPresenter->returnToHistory($context, $state, 'expense.history.unavailable');
            return;
        }
        if (!$details->isAuthor) {
            $this->answer($update, $context, 'expense.not_author', true);
            return;
        }

        $this->answer($update);
        $this->sessionPresenter->render($context, $state, ExpenseEditSession::fromDetails(
            $details,
            CurrencyCode::fromString($context->activeFamily->reportingCurrency),
            $context->activeFamily->defaultExchangeRateProvider,
            Timezone::fromString($context->activeFamily->timezone),
        ));
    }

    #[\Override]
    public function supportsCallback(?string $callbackData): bool
    {
        return str_starts_with($callbackData ?? '', \App\Presentation\Telegram\CallbackActions::EXPENSE_HISTORY_EDIT_SESSION_PREFIX);
    }

    #[\Override]
    public function handleCallback(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?ExpenseHistoryInteractionState $state,
    ): void {
        if ($update->callbackQueryId === null) {
            return;
        }
        $session = $state?->editSession;
        $callback = $this->callbackData->parse($update->callbackData);
        if (
            $state === null
            || !$this->stateMatchesUpdate($state, $context, $update)
            || $session === null
            || $callback === null
            || !$this->callbackData->matches($callback, $session)
        ) {
            $this->answer($update, $context, 'expense.history.edit.stale', true);
            return;
        }

        $this->callbackHandler->handle($update, $context, $state, $session, $callback['action']);
    }

    #[\Override]
    public function handleText(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?ExpenseHistoryInteractionState $state,
    ): void {
        if (
            $state === null
            || !$state->familyId->equals($context->activeFamily->familyId)
            || $state->chatId !== $context->chatId
            || $update->text === null
        ) {
            return;
        }
        $session = $state->editSession;
        if ($session === null || !$session->view->awaitsTextInput()) {
            return;
        }

        $this->textHandler->handle($update, $context, $state, $session);
    }

    private function stateMatchesUpdate(
        ExpenseHistoryInteractionState $state,
        TelegramFamilyMemberContext $context,
        TelegramUpdate $update,
    ): bool {
        return $update->callbackMessageId !== null
            && $state->isForCard($context->activeFamily->familyId, $context->chatId, $update->callbackMessageId);
    }

    private function answer(
        TelegramUpdate $update,
        ?TelegramFamilyMemberContext $context = null,
        ?string $key = null,
        bool $showAlert = false,
    ): void {
        if ($update->callbackQueryId === null) {
            return;
        }
        $text = $context === null || $key === null
            ? null
            : $this->translator->trans($key, [], null, $context->language);
        $this->telegramClient->answerCallbackQuery($update->callbackQueryId, $text, $showAlert);
    }
}
