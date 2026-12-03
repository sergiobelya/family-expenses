<?php

namespace App\Presentation\Telegram\Flow;

use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Core\Infrastructure\Persistence\Redis\UserInteractionState;
use App\Core\Infrastructure\Persistence\Redis\UserInteractionStateRepository;
use App\Family\Application\Query\GetUserFamiliesQuery;
use App\Expense\Application\ExpenseDraftService;
use App\Identity\Application\Command\ChangeUserLanguageCommand;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use App\Presentation\Telegram\Keyboard\MainMenuKeyboard;
use App\Presentation\Telegram\Keyboard\SupportedLanguages;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class SettingsFlowHandler implements UserContextFlowHandlerInterface
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private UserInteractionStateRepository $stateRepository,
        private TranslatorInterface $translator,
        private LocaleAwareInterface $localeAwareTranslator,
        private SettingsMenuRenderer $settingsMenuRenderer,
        private MainMenuKeyboard $mainMenuKeyboard,
        private ExpenseDraftService $expenseDraftService,
    ) {}

    #[\Override]
    public function supports(TelegramUpdate $update, TelegramUserContext $context, ?UserInteractionState $state = null): bool
    {
        if ($update->text === $this->translator->trans('main_menu.settings') || $update->text === '/settings') {
            return !($context instanceof TelegramFamilyMemberContext);
        }

        if ($update->callbackData === CallbackActions::SETTINGS_MAIN) {
            return !($context instanceof TelegramFamilyMemberContext);
        }

        // Language settings work for any context (user without active family, family member)
        if ($update->callbackData === CallbackActions::SETTINGS_LANG_SELECT) {
            return true;
        }

        return str_starts_with($update->callbackData ?? '', CallbackActions::SETTINGS_LANG_SET_PREFIX);
    }

    #[\Override]
    public function handle(TelegramUpdate $update, TelegramUserContext $context, ?UserInteractionState $state = null): void
    {
        $callbackData = $update->callbackData;
        if ($update->isCallbackQuery()) {
            $this->telegramClient->answerCallbackQuery($update->callbackQueryId);
        }

        if (
            $update->text === $this->translator->trans('main_menu.settings')
            || $update->text === '/settings'
            || $callbackData === CallbackActions::SETTINGS_MAIN
        ) {
            $this->settingsMenuRenderer->render($context);
            return;
        }

        if ($callbackData === CallbackActions::SETTINGS_LANG_SELECT) {
            $this->renderLanguageSelector($context);
            return;
        }

        if ($callbackData === null || !str_starts_with($callbackData, CallbackActions::SETTINGS_LANG_SET_PREFIX)) {
            return;
        }

        $language = substr($callbackData, strlen(CallbackActions::SETTINGS_LANG_SET_PREFIX));
        if (!SupportedLanguages::isSupported($language)) {
            return;
        }

        $this->stateRepository->clear($context->telegramUserId);
        $this->messageBusDispatcher->dispatchCommand(new ChangeUserLanguageCommand(
            userId: $context->user->getId(),
            language: $language,
        ));

        $this->localeAwareTranslator->setLocale($language);
        $families = $this->messageBusDispatcher->dispatchQuery(new GetUserFamiliesQuery($context->user->getId()));
        $activeFamilyId = $context instanceof TelegramFamilyMemberContext
            ? $context->activeFamily->getId()
            : $context->user->getActiveFamilyId();
        $hasActiveDraft = $activeFamilyId !== null
            && $this->expenseDraftService->hasActiveDraft($context->user->getId(), $activeFamilyId);
        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $this->translator->trans('settings.lang_changed', ['%{language}' => strtoupper($language)]),
            replyMarkup: $this->mainMenuKeyboard->build(count($families) > 1, $hasActiveDraft),
        );
        $this->settingsMenuRenderer->render($context);
    }

    private function renderLanguageSelector(TelegramUserContext $context): void
    {
        $builder = new InlineKeyboardBuilder();
        foreach (SupportedLanguages::localNames() as $code => $name) {
            $badge = $context->user->getLanguage() === $code ? ' ✅' : '';
            $builder->button($name . $badge, CallbackActions::SETTINGS_LANG_SET_PREFIX . $code)->row();
        }
        $builder->button($this->translator->trans('common.back'), CallbackActions::SETTINGS_MAIN)->row();

        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $this->translator->trans('settings.lang_selector_title'),
            replyMarkup: $builder->toArray(),
        );
    }

}
