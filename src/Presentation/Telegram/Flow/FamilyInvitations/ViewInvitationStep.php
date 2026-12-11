<?php

namespace App\Presentation\Telegram\Flow\FamilyInvitations;

use App\Core\Domain\ValueObject\InvitationId;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Family\Application\Query\FamilyInvitationView;
use App\Family\Application\Query\FamilyInvitationStatus;
use App\Family\Application\Query\GetFamilyInvitationQuery;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ViewInvitationStep implements FamilyInvitationsStepInterface
{
    public function __construct(
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private ListInvitationScreen $listInvitationScreen,
        private GetInvitationStatusLabel $getStatusLabel,
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
    ) {}

    #[\Override]
    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
    ): void {
        $activeFamily = $context->activeFamily;

        $invitationId = InvitationId::fromString(
            substr($update->callbackData ?? '', strlen(CallbackActions::FAMILY_INVITATION_VIEW_PREFIX)),
        );
        /** @var FamilyInvitationView|null $invitation */
        $invitation = $this->messageBusDispatcher->dispatchQuery(new GetFamilyInvitationQuery(
            $activeFamily->familyId,
            $invitationId,
            $context->user->getId(),
        ));

        if ($invitation === null) {
            $this->listInvitationScreen->renderList($context);
            return;
        }

        $status = ($this->getStatusLabel)($invitation->status);

        $details = $this->translator->trans('family.invite.details_title', [
            '%{status}' => $status,
            '%{uses}' => $invitation->usesCount,
            '%{max_uses}' => $invitation->maxUses ?? '∞',
            '%{expires_at}' => $invitation->expiresAt->format('Y-m-d H:i'),
        ]);

        $builder = new InlineKeyboardBuilder();
        if ($invitation->status === FamilyInvitationStatus::ACTIVE) {
            $builder->button($this->translator->trans('family.invite.revoke_btn'), CallbackActions::FAMILY_INVITATION_REVOKE_PREFIX . $invitation->invitationId->toRfc4122())->row();
        }
        $builder->button($this->translator->trans('common.back'), CallbackActions::FAMILY_INVITATIONS_LIST)->row();

        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $details,
            replyMarkup: $builder->toArray(),
        );
    }
}
