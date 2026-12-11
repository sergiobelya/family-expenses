<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Expense\Application\Query\ExpenseHistoryFilters;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseHistoryFilterStaleCallbackHandler
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private ExpenseHistoryInteractionStateRepository $stateRepository,
        private ExpenseHistoryPageRenderer $pageRenderer,
        private ExpenseHistoryFilterScreen $filterScreen,
        private TranslatorInterface $translator,
    ) {}

    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?ExpenseHistoryInteractionState $state,
    ): void {
        $this->answer($update, 'expense.history.stale_action', $context, true);
        $messageId = $update->callbackMessageId;
        if ($messageId === null) {
            return;
        }

        if ($state === null && $this->stateRepository->belongsToAnotherFlow($context->telegramUserId)) {
            return;
        }
        if (
            $state !== null
            && $state->familyId->equals($context->activeFamily->familyId)
            && ($state->chatId !== $context->chatId || $state->cardMessageId !== $messageId)
        ) {
            return;
        }

        if ($state !== null && $this->isCurrentContext($state, $context) && $state->view !== ExpenseHistoryView::PAGE) {
            $this->filterScreen->renderAndSave($context, $state, $this->trans('expense.history.stale_action', $context));

            return;
        }

        $filters = $state !== null && $this->isCurrentContext($state, $context)
            ? $state->filters
            : new ExpenseHistoryFilters();
        $this->pageRenderer->render(
            $context,
            null,
            $filters,
            $messageId,
            'expense.history.stale_action',
        );
    }

    private function isCurrentContext(
        ExpenseHistoryInteractionState $state,
        TelegramFamilyMemberContext $context,
    ): bool {
        return $state->familyId->equals($context->activeFamily->familyId) && $state->chatId === $context->chatId;
    }

    private function answer(
        TelegramUpdate $update,
        ?string $key = null,
        ?TelegramFamilyMemberContext $context = null,
        bool $showAlert = false,
    ): void {
        if ($update->callbackQueryId === null) {
            return;
        }
        $text = $key !== null && $context !== null ? $this->trans($key, $context) : null;
        $this->telegramClient->answerCallbackQuery($update->callbackQueryId, $text, $showAlert);
    }

    private function trans(string $key, TelegramFamilyMemberContext $context): string
    {
        return $this->translator->trans($key, [], null, $context->language);
    }
}
