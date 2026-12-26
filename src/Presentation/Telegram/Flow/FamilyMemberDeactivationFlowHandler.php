<?php

namespace App\Presentation\Telegram\Flow;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\FamilyMemberId;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Application\Command\DeactivateFamilyMemberCommand;
use App\Family\Application\Command\DeactivateFamilyMemberResult;
use App\Family\Application\Query\FamilyMemberView;
use App\Family\Application\Query\GetFamilyMembersQuery;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use App\Presentation\Telegram\MapExceptionToTranslatableMessage;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

final readonly class FamilyMemberDeactivationFlowHandler implements FamilyContextFlowHandlerInterface
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private MapExceptionToTranslatableMessage $exceptionToTranslation,
        private TranslatorInterface $translator,
    ) {}

    #[\Override]
    public function supports(TelegramUpdate $update, TelegramUserContext $context, ?UserInteractionState $state = null): bool
    {
        $data = $update->callbackData ?? '';

        return $context instanceof TelegramFamilyMemberContext
            && (str_starts_with($data, CallbackActions::FAMILY_MEMBER_DEACTIVATE_PREFIX)
                || str_starts_with($data, CallbackActions::FAMILY_MEMBER_DEACTIVATE_CONFIRM_PREFIX)
                || str_starts_with($data, CallbackActions::FAMILY_MEMBER_DEACTIVATE_CANCEL_PREFIX));
    }

    #[\Override]
    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?UserInteractionState $state = null,
    ): void {
        if ($update->callbackQueryId !== null) {
            $this->telegramClient->answerCallbackQuery($update->callbackQueryId);
        }

        $data = $update->callbackData ?? '';
        if (str_starts_with($data, CallbackActions::FAMILY_MEMBER_DEACTIVATE_PREFIX)) {
            $memberId = $this->parseMemberId($data, CallbackActions::FAMILY_MEMBER_DEACTIVATE_PREFIX);
            $memberId === null ? $this->showUnavailable($context) : $this->requestConfirmation($context, $memberId);
            return;
        }

        if (str_starts_with($data, CallbackActions::FAMILY_MEMBER_DEACTIVATE_CONFIRM_PREFIX)) {
            $memberId = $this->parseMemberId($data, CallbackActions::FAMILY_MEMBER_DEACTIVATE_CONFIRM_PREFIX);
            $memberId === null ? $this->showUnavailable($context) : $this->confirmDeactivation($context, $memberId);
            return;
        }

        if (str_starts_with($data, CallbackActions::FAMILY_MEMBER_DEACTIVATE_CANCEL_PREFIX)) {
            $this->cancelConfirmation($context);
            return;
        }

        $this->showUnavailable($context);
    }

    private function parseMemberId(string $data, string $prefix): ?FamilyMemberId
    {
        try {
            return FamilyMemberId::fromString(substr($data, strlen($prefix)));
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function requestConfirmation(TelegramFamilyMemberContext $context, FamilyMemberId $memberId): void
    {
        $member = $this->findMember($context, $memberId);
        if ($member === null) {
            $this->showUnavailable($context);
            return;
        }

        $isSelf = $member->userId->equals($context->user->getId());
        $buttons = new InlineKeyboardBuilder()
            ->button(
                $this->translator->trans('family.members.confirm_deactivate_btn'),
                CallbackActions::FAMILY_MEMBER_DEACTIVATE_CONFIRM_PREFIX . $memberId->toRfc4122(),
            )
            ->button(
                $this->translator->trans('family.members.cancel_deactivate_btn'),
                CallbackActions::FAMILY_MEMBER_DEACTIVATE_CANCEL_PREFIX . $memberId->toRfc4122(),
            )
            ->toArray();

        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $this->translator->trans('family.members.confirm_deactivate', [
                '%{user_id}' => substr($member->userId->toRfc4122(), 0, 8),
                '%{you}' => $isSelf ? $this->translator->trans('family.members.you_badge') : '',
            ]),
            replyMarkup: $buttons,
        );
    }

    private function confirmDeactivation(TelegramFamilyMemberContext $context, FamilyMemberId $memberId): void
    {
        try {
            $result = $this->messageBusDispatcher->dispatchCommand(new DeactivateFamilyMemberCommand(
                familyId: $context->activeFamily->familyId,
                memberId: $memberId,
                deactivatedByUserId: $context->user->getId(),
            ));
            if (!$result instanceof DeactivateFamilyMemberResult) {
                throw new \LogicException('Family member deactivation returned an unexpected result.');
            }
        } catch (Throwable $exception) {
            $this->showFailure($context, $exception);
            return;
        }

        $this->sendDeactivated($context, $result->deactivatedUserId);
    }

    private function sendDeactivated(TelegramFamilyMemberContext $context, UserId $deactivatedUserId): void
    {
        $isSelf = $deactivatedUserId->equals($context->user->getId());
        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $this->translator->trans($isSelf
                ? 'family.members.self_deactivated'
                : 'family.members.deactivated', [
                    '%{user_id}' => substr($deactivatedUserId->toRfc4122(), 0, 8),
                ]),
            replyMarkup: $isSelf
                ? (new InlineKeyboardBuilder())
                    ->button($this->translator->trans('main_menu.switch_family'), CallbackActions::FAMILY_SELECTOR)
                    ->toArray()
                : $this->familyButtons(),
        );
    }

    private function cancelConfirmation(TelegramFamilyMemberContext $context): void
    {
        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $this->translator->trans('family.members.deactivation_cancelled'),
            replyMarkup: $this->familyButtons(),
        );
    }

    private function findMember(TelegramFamilyMemberContext $context, FamilyMemberId $memberId): ?FamilyMemberView
    {
        /** @var FamilyMemberView[] $members */
        $members = $this->messageBusDispatcher->dispatchQuery(new GetFamilyMembersQuery(
            $context->activeFamily->familyId,
            $context->user->getId(),
        ));

        foreach ($members as $member) {
            if ($member->memberId->equals($memberId)) {
                return $member;
            }
        }

        return null;
    }

    private function showUnavailable(TelegramFamilyMemberContext $context): void
    {
        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $this->translator->trans('family.members.unavailable'),
            replyMarkup: $this->familyButtons(),
        );
    }

    private function showFailure(TelegramFamilyMemberContext $context, Throwable $exception): void
    {
        while ($exception instanceof HandlerFailedException) {
            $wrappedExceptions = $exception->getWrappedExceptions();
            if ($wrappedExceptions === []) {
                break;
            }
            $exception = array_values($wrappedExceptions)[0];
        }

        $message = ($this->exceptionToTranslation)($exception)->trans($this->translator, $context->language);
        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $message,
            replyMarkup: $this->familyButtons(),
        );
    }

    /**
     * @return array{inline_keyboard: list<list<array{text: string, callback_data?: string, url?: string}>>}
     */
    private function familyButtons(): array
    {
        return (new InlineKeyboardBuilder())
            ->button($this->translator->trans('family.members.back_btn'), CallbackActions::FAMILY_MEMBERS)
            ->button($this->translator->trans('common.main_menu'), CallbackActions::NAV_MAIN_MENU)
            ->toArray();
    }
}
