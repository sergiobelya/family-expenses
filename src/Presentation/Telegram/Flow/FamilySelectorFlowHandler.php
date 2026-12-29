<?php

namespace App\Presentation\Telegram\Flow;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Family\Application\Query\FamilySettingsView;
use App\Family\Application\Query\FamilySummaryView;
use App\Family\Application\Query\GetUserFamiliesQuery;
use App\Family\Application\Query\GetUserFamilySummariesQuery;
use App\Expense\Application\ExpenseDraftService;
use App\Identity\Application\Command\SwitchActiveFamilyCommand;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftEntry;
use App\Presentation\Telegram\Flow\Expense\ExpenseEntryIntent;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use App\Presentation\Telegram\TelegramUpdateIdempotencyKey;
use App\Presentation\Telegram\Keyboard\MainMenuKeyboard;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class FamilySelectorFlowHandler implements UserContextFlowHandlerInterface
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private MainMenuKeyboard $mainMenuKeyboard,
        private TranslatorInterface $translator,
        private ExpenseDraftService $expenseDraftService,
        private ExpenseDraftEntry $expenseDraftEntry,
    ) {}

    #[\Override]
    public function supports(TelegramUpdate $update, TelegramUserContext $context, ?UserInteractionState $state = null): bool
    {
        if ($update->text === '/switch' || $update->text === $this->translator->trans('main_menu.switch_family')) {
            return true;
        }

        if ($update->text === '/add' && !($context instanceof TelegramFamilyMemberContext)) {
            return true;
        }

        if (
            $update->callbackData === CallbackActions::FAMILY_SELECTOR
            || str_starts_with($update->callbackData ?? '', CallbackActions::FAMILY_SELECT_PREFIX)
            || str_starts_with($update->callbackData ?? '', CallbackActions::FAMILY_SELECT_FOR_EXPENSE_PREFIX)
            || str_starts_with($update->callbackData ?? '', CallbackActions::FAMILY_SELECT_FOR_EXPENSE_ADD_PREFIX)
            || str_starts_with($update->callbackData ?? '', CallbackActions::FAMILY_SELECT_FOR_EXPENSE_CONTINUE_PREFIX)
        ) {
            return true;
        }

        if (
            !($context instanceof TelegramFamilyMemberContext)
            && $update->text !== null
            && $this->mainMenuKeyboard->isFamilyScopedButton($update->text)
        ) {
            return true;
        }

        return false;
    }

    #[\Override]
    public function handle(TelegramUpdate $update, TelegramUserContext $context, ?UserInteractionState $state = null): void
    {
        if ($update->isCallbackQuery()) {
            $this->telegramClient->answerCallbackQuery($update->callbackQueryId);
        }

        if ($this->handleFamilySelectionCallback($update->updateId, $update->callbackData ?? '', $context)) {
            return;
        }

        $this->showFamilySelector($update, $context);
    }

    private function handleFamilySelectionCallback(
        int $updateId,
        string $callbackData,
        TelegramUserContext $context,
    ): bool {
        $callbackFamilySelectPrefix = array_find([
            CallbackActions::FAMILY_SELECT_FOR_EXPENSE_CONTINUE_PREFIX,
            CallbackActions::FAMILY_SELECT_FOR_EXPENSE_ADD_PREFIX,
            CallbackActions::FAMILY_SELECT_FOR_EXPENSE_PREFIX,
            CallbackActions::FAMILY_SELECT_PREFIX,
        ], fn($prefix) => str_starts_with($callbackData, $prefix));

        if ($callbackFamilySelectPrefix === null) {
            return false;
        }

        $expenseIntent = match ($callbackFamilySelectPrefix) {
            CallbackActions::FAMILY_SELECT_FOR_EXPENSE_CONTINUE_PREFIX => ExpenseEntryIntent::CONTINUE,
            CallbackActions::FAMILY_SELECT_FOR_EXPENSE_ADD_PREFIX,
            CallbackActions::FAMILY_SELECT_FOR_EXPENSE_PREFIX => ExpenseEntryIntent::ADD,
            default => null,
        };

        $this->handleFamilySelection(
            $updateId,
            FamilyId::fromString(substr($callbackData, strlen($callbackFamilySelectPrefix))),
            $context,
            $expenseIntent,
        );

        return true;
    }

    private function showFamilySelector(TelegramUpdate $update, TelegramUserContext $context): void
    {
        /** @var FamilySummaryView[] $families */
        $families = $this->messageBusDispatcher->dispatchQuery(new GetUserFamilySummariesQuery($context->user->getId()));
        if ($families === []) {
            $this->showFamilyOnboardingPrompt($context);
            return;
        }

        $activeFamilyId = $context->user->getActiveFamilyId();
        $expenseIntent = $this->entryIntent($update->text, $context->language);
        $familySelectPrefix = match ($expenseIntent) {
            ExpenseEntryIntent::ADD => CallbackActions::FAMILY_SELECT_FOR_EXPENSE_ADD_PREFIX,
            ExpenseEntryIntent::CONTINUE => CallbackActions::FAMILY_SELECT_FOR_EXPENSE_CONTINUE_PREFIX,
            null => CallbackActions::FAMILY_SELECT_PREFIX,
        };

        $builder = new InlineKeyboardBuilder();
        foreach ($families as $family) {
            $isActive = $activeFamilyId !== null && $activeFamilyId->equals($family->familyId);
            $badge = $isActive ? $this->translator->trans('family.selector.current_badge') : '';
            $label = $family->name . $badge;

            $builder->button($label, $familySelectPrefix . $family->familyId->toRfc4122())->row();
        }

        $builder->button($this->translator->trans('family.selector.create_new'), CallbackActions::FAMILY_CREATE_START)->row();
        $builder->button($this->translator->trans('common.main_menu'), CallbackActions::NAV_MAIN_MENU)->row();

        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $this->translator->trans('family.selector.title'),
            replyMarkup: $builder->toArray(),
        );
    }

    private function showFamilyOnboardingPrompt(TelegramUserContext $context): void
    {
        $builder = new InlineKeyboardBuilder()
            ->button(
                $this->translator->trans('family.onboarding.create_family_btn'),
                CallbackActions::FAMILY_CREATE_START,
            )
            ->toArray();

        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $this->translator->trans('family.onboarding.title') . "\n\n" . $this->translator->trans('family.onboarding.text'),
            replyMarkup: $builder,
        );
    }

    private function handleFamilySelection(
        int $updateId,
        FamilyId $familyId,
        TelegramUserContext $context,
        ?ExpenseEntryIntent $expenseIntent,
    ): void {
        $this->messageBusDispatcher->dispatchCommand(new SwitchActiveFamilyCommand(
            userId: $context->user->getId(),
            activeFamilyId: $familyId,
            idempotencyKey: TelegramUpdateIdempotencyKey::forUpdate($updateId, 'identity.active_family.select'),
        ));

        /** @var FamilySettingsView[] $families */
        $families = $this->messageBusDispatcher->dispatchQuery(new GetUserFamiliesQuery($context->user->getId()));
        $selectedFamilyName = '';
        $selectedFamily = null;
        foreach ($families as $family) {
            if ($family->familyId->equals($familyId)) {
                $selectedFamily = $family;
                $selectedFamilyName = $family->name;
                break;
            }
        }

        $message = $this->translator->trans('family.selector.switched', [
            '%{name}' => htmlspecialchars($selectedFamilyName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        ]);

        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $message,
            replyMarkup: $this->mainMenuKeyboard->build(
                $this->expenseDraftService->hasActiveDraft($context->user->getId(), $familyId),
            ),
        );

        if ($expenseIntent !== null && $selectedFamily !== null) {
            $this->expenseDraftEntry->startOrResume(
                new TelegramFamilyMemberContext($context, $selectedFamily),
                $expenseIntent,
                $updateId,
            );
        }
    }

    private function entryIntent(?string $text, string $locale): ?ExpenseEntryIntent
    {
        if ($text !== null && $this->mainMenuKeyboard->isContinueExpenseButton($text, $locale)) {
            return ExpenseEntryIntent::CONTINUE;
        }

        if ($text === '/add' || $text === $this->translator->trans('main_menu.add_expense')) {
            return ExpenseEntryIntent::ADD;
        }

        return null;
    }
}
