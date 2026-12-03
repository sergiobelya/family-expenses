<?php

namespace App\Presentation\Telegram\Flow;

use App\Core\Infrastructure\Persistence\Redis\UserInteractionState;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class FamilyOnboardingFlowHandler implements UserContextFlowHandlerInterface
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
    ) {}

    #[\Override]
    public function supports(TelegramUpdate $update, TelegramUserContext $context, ?UserInteractionState $state = null): bool
    {
        if ($context instanceof TelegramFamilyMemberContext) {
            return false;
        }

        if ($update->text === '/start' || $update->text === '/menu') {
            return true;
        }

        if ($update->callbackData === CallbackActions::NAV_ONBOARDING || $update->callbackData === CallbackActions::NAV_MAIN_MENU) {
            return true;
        }

        return false;
    }

    #[\Override]
    public function handle(TelegramUpdate $update, TelegramUserContext $context, ?UserInteractionState $state = null): void
    {
        if ($update->isCallbackQuery()) {
            $this->telegramClient->answerCallbackQuery($update->callbackQueryId);
        }

        $title = $this->translator->trans('family.onboarding.title');
        $text = $this->translator->trans('family.onboarding.text');
        $createBtn = $this->translator->trans('family.onboarding.create_family_btn');

        $keyboard = (new InlineKeyboardBuilder())
            ->button($createBtn, CallbackActions::FAMILY_CREATE_START)
            ->toArray();

        $message = sprintf("%s\n\n%s", $title, $text);

        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $message,
            replyMarkup: $keyboard,
        );
    }
}
