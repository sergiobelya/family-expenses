<?php

namespace App\Presentation\Telegram\Flow\FamilyInvitations;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Family\Application\Command\CreateInvitationCommand;
use App\Family\Application\Command\CreateInvitationResult;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use App\Presentation\Telegram\TelegramUpdateIdempotencyKey;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class CreateInvitationStep implements FamilyInvitationsStepInterface
{
    public function __construct(
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
        #[Autowire('%app.telegram_bot_username%')]
        private string $botUsername,
    ) {}

    #[\Override]
    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
    ): void {
        $activeFamily = $context->activeFamily;

        /** @var CreateInvitationResult $result */
        $result = $this->messageBusDispatcher->dispatchCommand(new CreateInvitationCommand(
            familyId: $activeFamily->familyId,
            maxUses: 1,
            expiresInHours: 48,
            userId: $context->user->getId(),
            idempotencyKey: TelegramUpdateIdempotencyKey::forUpdate($update->updateId, 'family.invitation.create'),
        ));

        $deepLink = sprintf('https://t.me/%s?start=invite_%s', $this->botUsername, $result->rawToken);

        $msg = $this->translator->trans('family.invite.create_success', [
            '%{family_name}' => htmlspecialchars($activeFamily->name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            '%{link}' => $deepLink,
            '%{max_uses}' => $result->maxUses ?? '∞',
        ]);

        $kb = new InlineKeyboardBuilder()
            ->button($this->translator->trans('family.members.invitations_btn'), CallbackActions::FAMILY_INVITATIONS_LIST)
            ->button($this->translator->trans('common.main_menu'), CallbackActions::NAV_MAIN_MENU)
            ->toArray();

        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $msg,
            replyMarkup: $kb,
        );
    }
}
