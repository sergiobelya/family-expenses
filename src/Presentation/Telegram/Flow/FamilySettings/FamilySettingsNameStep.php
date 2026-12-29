<?php

namespace App\Presentation\Telegram\Flow\FamilySettings;

use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\Interaction\UserInteractionStateRepositoryInterface;
use App\Family\Application\Command\UpdateFamilySettingsCommand;
use App\Family\Domain\ValueObject\FamilyName;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use App\Presentation\Telegram\MapExceptionToTranslatableMessage;
use App\Presentation\Telegram\TelegramUpdateIdempotencyKey;
use Symfony\Contracts\Translation\TranslatorInterface;

final class FamilySettingsNameStep implements FamilySettingsStepInterface
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private UserInteractionStateRepositoryInterface $stateRepository,
        private TranslatorInterface $translator,
        private MapExceptionToTranslatableMessage $exceptionToTranslation,
        private FamilySettingsRenderer $familySettingsRenderer,
    ) {}

    #[\Override]
    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        UserInteractionState $state,
    ): ?UserInteractionState {
        if ($update->callbackData === CallbackActions::SETTINGS_FAMILY_EDIT_NAME) {
            $this->startNameInput($context);
            return null;
        }

        if ($update->text !== null && !str_starts_with($update->text, '/')) {
            $this->processNameInput($update->updateId, $update->text, $context);
            return null;
        }

        return null;
    }

    private function startNameInput(TelegramFamilyMemberContext $context): void
    {
        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $this->translator->trans('settings.prompt_enter_name'),
            replyMarkup: (new InlineKeyboardBuilder())
                ->button($this->translator->trans('common.cancel'), CallbackActions::SETTINGS_FAMILY_VIEW)
                ->toArray(),
        );
    }

    private function processNameInput(
        int $updateId,
        string $text,
        TelegramFamilyMemberContext $context,
    ): void {
        $newName = trim($text);
        $this->stateRepository->clear($context->telegramUserId);

        try {
            $familyName = FamilyName::fromString($newName);
        } catch (InvalidValueException $e) {
            $this->telegramClient->sendMessage(
                chatId: $context->chatId,
                text: ($this->exceptionToTranslation)($e)->trans($this->translator, $context->language),
            );
            $this->familySettingsRenderer->render($context);
            return;
        }

        $this->messageBusDispatcher->dispatchCommand(new UpdateFamilySettingsCommand(
            familyId: $context->activeFamily->familyId,
            name: (string) $familyName,
            userId: $context->user->getId(),
            idempotencyKey: TelegramUpdateIdempotencyKey::forUpdate($updateId, 'family.settings.update'),
        ));

        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $this->translator->trans('settings.saved'),
        );

        $this->familySettingsRenderer->render($context);
    }

}
