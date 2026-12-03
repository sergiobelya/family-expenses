<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseDeleteScreen
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
    ) {}

    public function render(TelegramFamilyMemberContext $context, int $messageId): int
    {
        $keyboard = new InlineKeyboardBuilder();
        $keyboard->row()->button(
            $this->trans('expense.history.delete.confirm_button', $context),
            CallbackActions::EXPENSE_HISTORY_DELETE_CONFIRM,
        )->button(
            $this->trans('expense.history.delete.keep_button', $context),
            CallbackActions::EXPENSE_HISTORY_DELETE_KEEP,
        );

        return $this->telegramClient->editMessageOrReplace(
            $context->chatId,
            $messageId,
            $this->trans('expense.history.delete.prompt', $context),
            $keyboard->toArray(),
            $this->trans('expense.history.card_moved', $context),
        );
    }

    private function trans(string $key, TelegramFamilyMemberContext $context): string
    {
        return $this->translator->trans($key, [], null, $context->language);
    }
}
