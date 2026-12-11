<?php

namespace App\Presentation\Telegram\Flow\FamilySettings;

use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Family\Application\Query\FamilySettingsView;
use App\Family\Application\Query\GetFamilySettingsQuery;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class FamilySettingsRenderer
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private TranslatorInterface $translator,
    ) {}

    public function render(TelegramFamilyMemberContext $context): void
    {
        /** @var FamilySettingsView $family */
        $family = $this->messageBusDispatcher->dispatchQuery(new GetFamilySettingsQuery(
            $context->activeFamily->familyId,
            $context->user->getId(),
        ));

        $escapedFamilyName = $this->escape($family->name);
        $provider = $family->defaultExchangeRateProvider === null
            ? $this->translator->trans('family.provider.default_source')
            : $family->defaultExchangeRateProvider;
        $lines = [
            $this->translator->trans('settings.family_settings_title', [
                '%{family_name}' => $escapedFamilyName,
            ]),
            '',
            sprintf('• <b>%s:</b> %s', $this->translator->trans('settings.edit_name_btn'), $escapedFamilyName),
            sprintf('• <b>%s:</b> <code>%s</code>', $this->translator->trans('settings.edit_timezone_btn'), $family->timezone),
            sprintf('• <b>%s:</b> <code>%s</code>', $this->translator->trans('settings.edit_default_currency_btn'), $family->defaultExpenseCurrency),
            sprintf('• <b>%s:</b> <code>%s</code>', $this->translator->trans('settings.edit_reporting_currency_btn'), $family->reportingCurrency),
            sprintf('• <b>%s:</b> <code>%s</code>', $this->translator->trans('settings.edit_provider_btn'), $this->escape($provider)),
        ];

        $kb = (new InlineKeyboardBuilder())
            ->button($this->translator->trans('settings.edit_name_btn'), CallbackActions::SETTINGS_FAMILY_EDIT_NAME)
            ->button($this->translator->trans('settings.edit_timezone_btn'), CallbackActions::SETTINGS_FAMILY_EDIT_TZ)
            ->row()
            ->button($this->translator->trans('settings.edit_default_currency_btn'), CallbackActions::SETTINGS_FAMILY_EDIT_DEF_CURR)
            ->button($this->translator->trans('settings.edit_reporting_currency_btn'), CallbackActions::SETTINGS_FAMILY_EDIT_REP_CURR)
            ->row()
            ->button($this->translator->trans('settings.edit_provider_btn'), CallbackActions::SETTINGS_FAMILY_EDIT_PROVIDER)
            ->row()
            ->button($this->translator->trans('common.back'), CallbackActions::SETTINGS_MAIN)
            ->toArray();

        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: implode("\n", $lines),
            replyMarkup: $kb,
        );
    }

    private function escape(string $provider): string
    {
        return htmlspecialchars($provider, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
