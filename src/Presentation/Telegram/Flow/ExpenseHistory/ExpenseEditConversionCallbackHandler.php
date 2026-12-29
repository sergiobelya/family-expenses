<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseEditConversionCallbackHandler
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private ExpenseEditSessionPresenter $sessionPresenter,
        private ExpenseEditConversionAction $conversionAction,
        private TranslatorInterface $translator,
    ) {}

    public function supports(string $action): bool
    {
        return in_array($action, ['manual_rate', 'retry_rate', 'use_automatic', 'no_conversion'], true);
    }

    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseEditSession $session,
        string $action,
    ): void {
        if ($action === 'manual_rate') {
            $this->answer($update);
            $this->sessionPresenter->render($context, $state, $session->transition(ExpenseEditView::RATE_INPUT));
            return;
        }

        $next = match ($action) {
            'retry_rate' => $this->conversionAction->retry($context, $session, $update->updateId),
            'use_automatic' => $this->conversionAction->useAutomatic($context, $session),
            'no_conversion' => $this->conversionAction->saveWithoutConversion($context, $session),
            default => null,
        };
        if ($next === null) {
            $this->answer($update, $context, 'expense.history.edit.stale', true);
            return;
        }

        $this->answer($update);
        $this->sessionPresenter->render($context, $state, $next);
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
