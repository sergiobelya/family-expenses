<?php

namespace App\Presentation\Telegram\Flow;

use App\Core\Infrastructure\Persistence\Redis\UserInteractionState;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Family\Application\Query\GetUserFamilyCountQuery;
use App\Expense\Application\ExpenseDraftService;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Keyboard\MainMenuKeyboard;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class MainMenuFlowHandler implements FamilyContextFlowHandlerInterface
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private MainMenuKeyboard $mainMenuKeyboard,
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private TranslatorInterface $translator,
        private ExpenseDraftService $expenseDraftService,
    ) {}

    #[\Override]
    public function supports(TelegramUpdate $update, TelegramUserContext $context, ?UserInteractionState $state = null): bool
    {
        if ($update->text === '/start' || $update->text === '/menu') {
            return true;
        }

        if ($update->callbackData === CallbackActions::NAV_MAIN_MENU) {
            return true;
        }

        if ($update->text === $this->translator->trans('common.main_menu')) {
            return true;
        }

        if ($update->text !== null) {
            $knownButtons = [
                $this->translator->trans('main_menu.reports'),
                $this->translator->trans('main_menu.recurring'),
            ];

            return in_array($update->text, $knownButtons, true);
        }

        return false;
    }

    #[\Override]
    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?UserInteractionState $state = null,
    ): void {
        if ($update->isCallbackQuery()) {
            $this->telegramClient->answerCallbackQuery($update->callbackQueryId);
        }

        $activeFamily = $context->activeFamily;

        $familyCount = $this->messageBusDispatcher->dispatchQuery(new GetUserFamilyCountQuery($context->user->getId()));
        $hasMultipleFamilies = $familyCount > 1;
        $hasActiveDraft = $this->expenseDraftService->hasActiveDraft(
            $context->user->getId(),
            $activeFamily->familyId,
        );
        $isFullMenuRequest = $update->callbackData === CallbackActions::NAV_MAIN_MENU
            || $update->text === $this->translator->trans('common.main_menu');

        if (
            $update->text !== null
            && !in_array($update->text, ['/start', '/menu'], true)
            && !$isFullMenuRequest
        ) {
            // Reports and recurring flows are implemented in later phases.
            $this->telegramClient->sendMessage(
                chatId: $context->chatId,
                text: $this->translator->trans('main_menu.feature_coming_soon'),
                replyMarkup: $this->mainMenuKeyboard->build($hasActiveDraft),
            );
            return;
        }

        $welcomeText = $this->translator->trans('main_menu.welcome_text', [
            '%{family_name}' => htmlspecialchars($activeFamily->name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        ]);

        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $welcomeText,
            replyMarkup: $isFullMenuRequest
                ? $this->mainMenuKeyboard->buildFull($hasMultipleFamilies, $hasActiveDraft)
                : $this->mainMenuKeyboard->build($hasActiveDraft),
        );
    }
}
