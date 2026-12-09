<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Keyboard\MainMenuKeyboard;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseDraftReplyKeyboardUpdater
{
    private const string KEYBOARD_REFRESH_TEXT = "\u{2063}";

    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private MainMenuKeyboard $mainMenuKeyboard,
        private TranslatorInterface $translator,
    ) {}

    public function update(TelegramFamilyMemberContext $context, bool $hasActiveDraft): void
    {
        $messageKey = $hasActiveDraft
            ? 'expense.add.keyboard.draft_started'
            : 'expense.add.keyboard.draft_ended';

        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $this->translator->trans($messageKey, [], null, $context->language),
            replyMarkup: $this->mainMenuKeyboard->build($hasActiveDraft),
        );
    }

    public function refreshWithoutNotice(TelegramFamilyMemberContext $context, bool $hasActiveDraft): void
    {
        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: self::KEYBOARD_REFRESH_TEXT,
            replyMarkup: $this->mainMenuKeyboard->build($hasActiveDraft),
            disableNotification: true,
        );
    }
}
