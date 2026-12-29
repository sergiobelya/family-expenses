<?php

namespace App\Presentation\Telegram\Flow\FamilySettings;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use App\Family\Application\Command\UpdateFamilySettingsCommand;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Keyboard\ExchangeRateProviderOptions;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use App\Presentation\Telegram\TelegramUpdateIdempotencyKey;
use Symfony\Contracts\Translation\TranslatorInterface;

final class FamilySettingsProviderStep implements FamilySettingsStepInterface
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private TranslatorInterface $translator,
        private FamilySettingsRenderer $familySettingsRenderer,
    ) {}

    #[\Override]
    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        UserInteractionState $state,
    ): ?UserInteractionState {
        $callbackData = $update->callbackData;
        // Provider selector
        if ($update->callbackData === CallbackActions::SETTINGS_FAMILY_EDIT_PROVIDER) {
            $this->renderProviderSelector($context);
            return null;
        }

        if ($callbackData !== null && str_starts_with($callbackData, CallbackActions::SETTINGS_FAMILY_PROVIDER_PAGE_PREFIX)) {
            $page = substr($callbackData, strlen(CallbackActions::SETTINGS_FAMILY_PROVIDER_PAGE_PREFIX));
            $this->renderProviderSelector($context, ctype_digit($page) ? (int) $page : 0);
            return null;
        }

        // Set provider
        if ($callbackData !== null && str_starts_with($callbackData, CallbackActions::SETTINGS_FAMILY_SET_PROVIDER_PREFIX)) {
            $providerId = substr($callbackData, strlen(CallbackActions::SETTINGS_FAMILY_SET_PROVIDER_PREFIX));
            if ($callbackData === CallbackActions::SETTINGS_FAMILY_SET_PROVIDER_NONE) {
                $this->messageBusDispatcher->dispatchCommand(new UpdateFamilySettingsCommand(
                    familyId: $context->activeFamily->familyId,
                    userId: $context->user->getId(),
                    clearDefaultExchangeRateProvider: true,
                    idempotencyKey: TelegramUpdateIdempotencyKey::forUpdate($update->updateId, 'family.settings.update'),
                ));

                $this->telegramClient->sendMessage(
                    chatId: $context->chatId,
                    text: $this->translator->trans('settings.saved'),
                );
                $this->familySettingsRenderer->render($context);
                return null;
            }

            $provider = ExchangeRateProvider::tryFromString($providerId);
            if ($provider === null) {
                $this->telegramClient->sendMessage(
                    chatId: $context->chatId,
                    text: $this->translator->trans('settings.unsupported_provider'),
                );
                return null;
            }

            $this->messageBusDispatcher->dispatchCommand(new UpdateFamilySettingsCommand(
                familyId: $context->activeFamily->familyId,
                defaultExchangeRateProvider: $provider->id,
                userId: $context->user->getId(),
                idempotencyKey: TelegramUpdateIdempotencyKey::forUpdate($update->updateId, 'family.settings.update'),
            ));

            $this->telegramClient->sendMessage(
                chatId: $context->chatId,
                text: $this->translator->trans('settings.saved'),
            );
            $this->familySettingsRenderer->render($context);
            return null;
        }

        return null;
    }

    private function renderProviderSelector(TelegramFamilyMemberContext $context, int $page = 0): void
    {
        $page = ExchangeRateProviderOptions::normalizePage($page);
        $builder = new InlineKeyboardBuilder();
        $builder
            ->button(
                $this->translator->trans('family.provider.default_source'),
                CallbackActions::SETTINGS_FAMILY_SET_PROVIDER_NONE,
            )
            ->row();
        foreach (ExchangeRateProviderOptions::page($page) as $provider) {
            $builder
                ->button(
                    sprintf('%s (%s)', $provider->name, strtoupper($provider->id)),
                    CallbackActions::SETTINGS_FAMILY_SET_PROVIDER_PREFIX . $provider->id,
                )
                ->row();
        }

        if ($page > 0) {
            $builder->button(
                $this->translator->trans('selector.previous'),
                CallbackActions::SETTINGS_FAMILY_PROVIDER_PAGE_PREFIX . ($page - 1),
            );
        }
        if ($page < ExchangeRateProviderOptions::pageCount() - 1) {
            $builder->button(
                $this->translator->trans('selector.next'),
                CallbackActions::SETTINGS_FAMILY_PROVIDER_PAGE_PREFIX . ($page + 1),
            );
        }
        if ($page > 0 || $page < ExchangeRateProviderOptions::pageCount() - 1) {
            $builder->row();
        }
        $kb = $builder
            ->button($this->translator->trans('common.back'), CallbackActions::SETTINGS_FAMILY_VIEW)
            ->toArray();

        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $this->translator->trans('settings.prompt_select_provider') . "\n" . $this->translator->trans(
                'selector.page',
                ['%{current}' => $page + 1, '%{total}' => ExchangeRateProviderOptions::pageCount()],
            ),
            replyMarkup: $kb,
        );
    }

}
