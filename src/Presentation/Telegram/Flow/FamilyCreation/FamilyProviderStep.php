<?php

namespace App\Presentation\Telegram\Flow\FamilyCreation;

use App\Core\Infrastructure\Persistence\Redis\UserInteractionState;
use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Keyboard\ExchangeRateProviderOptions;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use Symfony\Contracts\Translation\TranslatorInterface;

final class FamilyProviderStep implements FamilyCreationStepInterface
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
    ) {}

    #[\Override]
    public function handle(
        TelegramUpdate $update,
        TelegramUserContext $context,
        UserInteractionState $state,
    ): ?UserInteractionState {
        $callbackData = $update->callbackData;
        $data = $state->data;

        if ($callbackData === CallbackActions::FAMILY_CREATE_PROVIDER_NONE) {
            $data['provider'] = null;
            return new UserInteractionState($context->telegramUserId, 'family_create', 'confirm', $data);
        }

        if ($callbackData !== null && str_starts_with($callbackData, CallbackActions::FAMILY_CREATE_PROVIDER_PAGE_PREFIX)) {
            $page = substr($callbackData, strlen(CallbackActions::FAMILY_CREATE_PROVIDER_PAGE_PREFIX));
            $this->renderProviderSelector($context, ctype_digit($page) ? (int) $page : 0);
            return null;
        }

        if (
            $callbackData === null
            || !str_starts_with($callbackData, CallbackActions::FAMILY_CREATE_PROVIDER_PREFIX)
        ) {
            return null;
        }

        $providerId = substr($callbackData, strlen(CallbackActions::FAMILY_CREATE_PROVIDER_PREFIX));
        $provider = ExchangeRateProvider::tryFromString($providerId);
        if ($provider === null) {
            $this->telegramClient->sendMessage(
                chatId: $context->chatId,
                text: $this->translator->trans('family.create.unsupported_provider'),
            );
            return null;
        }

        $data['provider'] = $provider->id;
        return new UserInteractionState($context->telegramUserId, 'family_create', 'confirm', $data);
    }

    public function renderProviderSelector(TelegramUserContext $context, int $page = 0): void
    {
        $page = ExchangeRateProviderOptions::normalizePage($page);
        $builder = new InlineKeyboardBuilder();
        $builder
            ->button(
                $this->translator->trans('family.provider.default_source'),
                CallbackActions::FAMILY_CREATE_PROVIDER_NONE,
            )
            ->row();
        foreach (ExchangeRateProviderOptions::page($page) as $provider) {
            $builder
                ->button(
                    sprintf('%s (%s)', $provider->name, strtoupper($provider->id)),
                    CallbackActions::FAMILY_CREATE_PROVIDER_PREFIX . $provider->id,
                )
                ->row();
        }

        if ($page > 0) {
            $builder->button(
                $this->translator->trans('selector.previous'),
                CallbackActions::FAMILY_CREATE_PROVIDER_PAGE_PREFIX . ($page - 1),
            );
        }
        if ($page < ExchangeRateProviderOptions::pageCount() - 1) {
            $builder->button(
                $this->translator->trans('selector.next'),
                CallbackActions::FAMILY_CREATE_PROVIDER_PAGE_PREFIX . ($page + 1),
            );
        }
        if ($page > 0 || $page < ExchangeRateProviderOptions::pageCount() - 1) {
            $builder->row();
        }
        $kb = $builder
            ->button($this->translator->trans('common.cancel'), CallbackActions::FAMILY_CREATE_CANCEL)
            ->toArray();

        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $this->translator->trans('family.create.step_provider') . "\n" . $this->translator->trans(
                'selector.page',
                ['%{current}' => $page + 1, '%{total}' => ExchangeRateProviderOptions::pageCount()],
            ),
            replyMarkup: $kb,
        );
    }
}
