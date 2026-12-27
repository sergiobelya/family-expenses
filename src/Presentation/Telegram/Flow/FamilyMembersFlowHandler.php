<?php

namespace App\Presentation\Telegram\Flow;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Family\Application\Query\FamilyMemberView;
use App\Family\Application\Query\GetFamilyMembersQuery;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class FamilyMembersFlowHandler implements FamilyContextFlowHandlerInterface
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private TranslatorInterface $translator,
    ) {}

    #[\Override]
    public function supports(TelegramUpdate $update, TelegramUserContext $context, ?UserInteractionState $state = null): bool
    {
        if ($update->text === $this->translator->trans('main_menu.members')) {
            return true;
        }

        if ($update->callbackData === CallbackActions::FAMILY_MEMBERS) {
            return true;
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

        $members = $this->messageBusDispatcher->dispatchQuery(new GetFamilyMembersQuery(
            $context->activeFamily->familyId,
            $context->user->getId(),
        ));
        $lines = [
            $this->translator->trans('family.members.title', [
                '%{family_name}' => htmlspecialchars($context->activeFamily->name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            ]),
            '',
            ...$this->memberRows($members, $context),
        ];

        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: implode("\n", $lines),
            replyMarkup: $this->memberKeyboard($members, $context),
        );
    }

    /**
     * @param FamilyMemberView[] $members
     * @return string[]
     */
    private function memberRows(array $members, TelegramFamilyMemberContext $context): array
    {
        $rows = [];
        foreach ($members as $member) {
            $isYou = $member->userId->equals($context->user->getId());
            $rows[] = $this->translator->trans('family.members.member_row', [
                '%{user_id}' => $this->shortUserId($member),
                '%{you}' => $isYou ? $this->translator->trans('family.members.you_badge') : '',
                '%{joined_at}' => $member->joinedAt->format('Y-m-d'),
            ]);
        }

        return $rows;
    }

    /**
     * @param FamilyMemberView[] $members
     * @return array{inline_keyboard: list<list<array{text: string, callback_data?: string, url?: string}>>}
     */
    private function memberKeyboard(array $members, TelegramFamilyMemberContext $context): array
    {
        $builder = new InlineKeyboardBuilder();
        foreach ($members as $member) {
            $buttonBadge = $member->userId->equals($context->user->getId())
                ? $this->translator->trans('family.members.you_button_badge')
                : '';
            $builder->button(
                $this->translator->trans('family.members.deactivate_btn', [
                    '%{user_id}' => $this->shortUserId($member),
                    '%{you}' => $buttonBadge,
                ]),
                CallbackActions::FAMILY_MEMBER_DEACTIVATE_PREFIX . $member->memberId->toRfc4122(),
            )->row();
        }

        return $builder
            ->button($this->translator->trans('family.members.invite_btn'), CallbackActions::FAMILY_INVITE_CREATE)
            ->button($this->translator->trans('family.members.invitations_btn'), CallbackActions::FAMILY_INVITATIONS_LIST)
            ->row()
            ->button($this->translator->trans('common.main_menu'), CallbackActions::NAV_MAIN_MENU)
            ->toArray();
    }

    private function shortUserId(FamilyMemberView $member): string
    {
        return substr($member->userId->toRfc4122(), 0, 8);
    }
}
