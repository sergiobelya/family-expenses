<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Reporting\Application\Api\ExpenseReportServiceInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseReportFlowHandler implements ExpenseReportFlowHandlerInterface
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private ExpenseReportServiceInterface $reports,
        private ExpenseReportSessionPresenterInterface $presenter,
        private ExpenseReportCallbackData $callbackData,
        private ExpenseReportSettingsFlowInterface $settingsFlow,
        private ExpenseReportRateChoiceFlowInterface $rateChoiceFlow,
        private ExpenseReportResultFlowInterface $resultFlow,
        private ExpenseReportOutcomeDeliveryInterface $outcomeDelivery,
        private ExpenseReportExportDeliveryInterface $exportDelivery,
        private TranslatorInterface $translator,
    ) {}

    #[\Override]
    public function supports(
        TelegramUpdate $update,
        TelegramUserContext $context,
        ?UserInteractionState $state = null,
    ): bool {
        if (
            str_starts_with($update->callbackData ?? '', CallbackActions::EXPENSE_REPORT_PREFIX)
            || $update->text === '/reports'
            || $update->text === $this->trans('main_menu.reports', $context)
        ) {
            return true;
        }

        return $update->text !== null
            && !str_starts_with(trim($update->text), '/')
            && $context instanceof TelegramFamilyMemberContext
            && ExpenseReportInteractionState::fromUserState($state)?->acceptsText($context) === true;
    }

    #[\Override]
    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?UserInteractionState $state = null,
    ): void {
        if ($update->callbackQueryId !== null) {
            $this->handleCallback($update, $context, $state);

            return;
        }
        if ($update->text === '/reports' || $update->text === $this->trans('main_menu.reports', $context)) {
            if ($this->outcomeDelivery->deliverPendingForUser($context)
                || $this->exportDelivery->deliverPendingForUser($context)) {
                return;
            }
            $this->settingsFlow->start($context, $update->updateId);

            return;
        }

        $this->handleText($update, $context, $state);
    }

    private function handleCallback(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?UserInteractionState $userState,
    ): void {
        $callback = $this->callbackData->parse($update->callbackData);
        if ($callback === null) {
            $this->answerStale($update, $context);

            return;
        }
        $report = $this->reports->find(
            $callback->sessionId,
            $context->activeFamily->familyId,
            $context->user->getId(),
        );
        if ($report === null) {
            $this->answerStale($update, $context);
            $this->telegramClient->sendMessage($context->chatId, $this->trans('expense.report.expired', $context));

            return;
        }
        $session = $this->presenter->present($report, $context);
        if ($session->revision !== $callback->revision) {
            $this->answerStale($update, $context);
            $this->renderCurrent($context, $session, $userState, $update->callbackMessageId);

            return;
        }
        $interactionState = ExpenseReportInteractionState::fromUserState($userState);
        if ($interactionState !== null && $interactionState->sessionId() !== $session->id) {
            $this->answerStale($update, $context);

            return;
        }
        if (
            (in_array($callback->action, ['csv', 'xl'], true)
                && $interactionState?->step !== ExpenseReportInteractionState::EXPORT_CHOICES)
            || ($callback->action === 'cr' && $interactionState?->step !== ExpenseReportInteractionState::EXPORT_ERROR)
        ) {
            $this->answerStale($update, $context);

            return;
        }
        $messageId = $update->callbackMessageId
            ?? $interactionState?->messageId();
        if ($messageId === null) {
            $this->answerStale($update, $context);

            return;
        }

        if ($update->callbackQueryId !== null) {
            $this->telegramClient->answerCallbackQuery($update->callbackQueryId);
        }
        if ($callback->action === 'st') {
            if ($interactionState?->step === ExpenseReportInteractionState::EXPORT_PROCESSING) {
                $this->exportDelivery->checkStatus($context, $session, $interactionState, $messageId);

                return;
            }
            if ($this->outcomeDelivery->deliverCurrent($session)) {
                return;
            }
        }
        if ($callback->action === 'cr') {
            $this->exportDelivery->retry($context, $session, $interactionState, $messageId, $update->updateId);

            return;
        }

        $handled = $this->settingsFlow->handleCallback(
            $callback->action,
            $callback->value,
            $context,
            $session,
            $messageId,
            $userState,
        ) || $this->rateChoiceFlow->handleCallback(
            $callback->action,
            $callback->value,
            $context,
            $session,
            $messageId,
            $userState,
        ) || $this->resultFlow->handleCallback(
            $callback->action,
            $callback->value,
            $context,
            $session,
            $messageId,
            $update->updateId,
        );
        if (!$handled) {
            $this->telegramClient->sendMessage($context->chatId, $this->trans('expense.report.stale', $context));

            return;
        }
    }

    private function handleText(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?UserInteractionState $userState,
    ): void {
        $state = ExpenseReportInteractionState::fromUserState($userState);
        $sessionId = $state?->sessionId();
        if ($state === null || $sessionId === null || $update->text === null) {
            return;
        }
        $report = $this->reports->find(
            $sessionId,
            $context->activeFamily->familyId,
            $context->user->getId(),
        );
        if ($report === null) {
            $this->telegramClient->sendMessage($context->chatId, $this->trans('expense.report.expired', $context));

            return;
        }
        $session = $this->presenter->present(
            $report,
            $context,
            ($state->data['time_grouping_explicit'] ?? false) === true,
        );
        if ($state->step === ExpenseReportInteractionState::AWAIT_MANUAL_RATE) {
            $this->rateChoiceFlow->handleText($update->text, $context, $session, $state);

            return;
        }
        $this->settingsFlow->handleText($update->text, $context, $session, $state);
    }

    private function renderCurrent(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ?UserInteractionState $userState,
        ?int $messageId,
    ): void {
        if ($userState?->step === ExpenseReportInteractionState::RATE_CHOICES) {
            $unavailableCurrencies = ExpenseReportInteractionState::fromUserState($userState)?->unavailableCurrencies() ?? [];
            $this->rateChoiceFlow->renderChoices($context, $session, $messageId, $unavailableCurrencies);

            return;
        }
        if ($this->resultFlow->renderCurrent(
            $session,
            ExpenseReportInteractionState::fromUserState($userState),
            $messageId,
        )) {
            return;
        }
        $this->settingsFlow->render($context, $session, $messageId);
    }

    private function answerStale(TelegramUpdate $update, TelegramFamilyMemberContext $context): void
    {
        if ($update->callbackQueryId !== null) {
            $this->telegramClient->answerCallbackQuery(
                $update->callbackQueryId,
                $this->trans('expense.report.stale', $context),
                true,
            );
        }
    }


    private function trans(string $key, TelegramUserContext $context): string
    {
        return $this->translator->trans($key, [], null, $context->language);
    }
}
