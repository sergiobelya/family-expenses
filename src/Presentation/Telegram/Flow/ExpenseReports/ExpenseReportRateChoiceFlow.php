<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Flow\Expense\ManualExpenseRateParser;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Reporting\Application\Command\GenerateExpenseReportCommand;
use App\Reporting\Application\Api\ExpenseReportServiceInterface;
use App\Reporting\Domain\ValueObject\ExpenseReportRateChoice;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use Throwable;

final readonly class ExpenseReportRateChoiceFlow implements ExpenseReportRateChoiceFlowInterface
{
    public function __construct(
        private ExpenseReportServiceInterface $reports,
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private ExpenseReportSessionPresenterInterface $presenter,
        private ExpenseReportRateRequirementsFinder $requirementsFinder,
        private ExpenseReportRateChoiceSelection $choiceSelection,
        private ExpenseReportScreen $screen,
        private ExpenseReportRateChoiceScreen $rateChoiceScreen,
        private ManualExpenseRateParser $rateParser,
        private ExpenseReportSettingsFlow $settingsFlow,
    ) {}

    #[\Override]
    public function handleCallback(
        string $action,
        ?string $value,
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        ?UserInteractionState $userState,
    ): bool {
        $unavailableCurrencies = $session->unavailableCurrencies;
        switch ($action) {
            case 'r':
                $this->renderChoices($context, $session, $messageId, $unavailableCurrencies);

                return true;
            case 'a':
                $updated = $this->choiceSelection->setAutomatic($context, $session, $value) ?? $session;
                $this->renderChoices($context, $updated, $messageId, $unavailableCurrencies);

                return true;
            case 'u':
                $updated = $this->choiceSelection->unconverted($context, $session, $value, $unavailableCurrencies) ?? $session;
                $this->renderChoices($context, $updated, $messageId, $unavailableCurrencies);

                return true;
            case 'm':
            case 'me':
                $this->beginManualRate($context, $session, $messageId, $value, $unavailableCurrencies);

                return true;
            case 'mc':
                $this->confirmManualRate($context, $session, $messageId, $value, $userState);

                return true;
            case 'aa':
                $updated = $this->choiceSelection->setAutomaticForAll($context, $session);
                $this->renderChoices($context, $updated, $messageId, $unavailableCurrencies);

                return true;
            case 'b':
                $this->goBack($context, $session, $messageId, $userState);

                return true;
            case 'x':
                $this->generate($context, $session, $messageId, $userState);

                return true;
        }

        return false;
    }

    #[\Override]
    public function handleText(
        string $text,
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ExpenseReportInteractionState $state,
    ): void {
        $requirement = $this->choiceSelection->requirement($session, $state->sourceCurrency());
        if ($requirement === null) {
            $this->renderChoices($context, $session, $state->messageId(), $session->unavailableCurrencies);

            return;
        }
        try {
            $rate = (string) $this->rateParser->parse($text);
        } catch (\InvalidArgumentException) {
            $messageId = $this->rateChoiceScreen->showManualRatePrompt(
                $context,
                $session,
                $requirement,
                $state->messageId(),
                'expense.report.invalid_rate',
            );
            $this->saveState(
                $context,
                ExpenseReportInteractionState::AWAIT_MANUAL_RATE,
                $session,
                $messageId,
                [
                    'source_currency' => (string) $requirement->sourceCurrency,
                    'unavailable_currencies' => $session->unavailableCurrencies,
                ],
            );

            return;
        }

        $messageId = $this->rateChoiceScreen->showManualRateConfirmation(
            $context,
            $session,
            $requirement,
            $rate,
            $state->messageId(),
        );
        $this->saveState(
            $context,
            ExpenseReportInteractionState::CONFIRM_MANUAL_RATE,
            $session,
            $messageId,
            [
                'source_currency' => (string) $requirement->sourceCurrency,
                'manual_rate' => $rate,
                'unavailable_currencies' => $session->unavailableCurrencies,
            ],
        );
    }

    /** @param list<string> $unavailableCurrencies */
    #[\Override]
    public function renderChoices(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ?int $messageId,
        ?array $unavailableCurrencies = null,
    ): void {
        $unavailableCurrencies ??= $session->unavailableCurrencies;
        $requirements = $this->requirementsFinder->find($session);
        if ($requirements->requirements === []) {
            $this->settingsFlow->render($context, $session, $messageId);

            return;
        }
        $messageId = $this->rateChoiceScreen->showRateChoices(
            $context,
            $session,
            $requirements,
            $messageId,
            $unavailableCurrencies,
        );
        $this->saveState(
            $context,
            ExpenseReportInteractionState::RATE_CHOICES,
            $session,
            $messageId,
            $unavailableCurrencies === [] ? [] : ['unavailable_currencies' => $unavailableCurrencies],
        );
    }

    public function showProgress(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ?int $messageId,
    ): int {
        $messageId = $this->screen->showProgress($context, $session, $messageId);
        $this->saveState(
            $context,
            ExpenseReportInteractionState::PROCESSING,
            $session,
            $messageId,
            [
                'generation_stage' => ExpenseReportGenerationStage::GENERATING->value,
                'generation_revision' => $session->revision + 1,
            ],
        );

        return $messageId;
    }

    public function startGeneration(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ?int $messageId,
        bool $retry = false,
    ): void {
        $progressMessageId = $this->showProgress($context, $session, $messageId);
        $this->messageBusDispatcher->dispatchCommand(new GenerateExpenseReportCommand(
            ExpenseReportId::fromString($session->id),
            $session->familyId,
            $session->requestedByUserId,
            $session->revision,
            $retry,
        ));
    }

    /** @param list<string> $unavailableCurrencies */
    private function beginManualRate(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        ?string $currency,
        array $unavailableCurrencies,
    ): void {
        $requirement = $this->choiceSelection->requirement($session, $currency);
        if ($requirement === null) {
            $this->renderChoices($context, $session, $messageId, $unavailableCurrencies);

            return;
        }
        $messageId = $this->rateChoiceScreen->showManualRatePrompt($context, $session, $requirement, $messageId);
        $this->saveState(
            $context,
            ExpenseReportInteractionState::AWAIT_MANUAL_RATE,
            $session,
            $messageId,
            [
                'source_currency' => (string) $requirement->sourceCurrency,
                'unavailable_currencies' => $unavailableCurrencies,
            ],
        );
    }

    private function confirmManualRate(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        ?string $currency,
        ?UserInteractionState $userState,
    ): void {
        $requirement = $this->choiceSelection->requirement($session, $currency);
        $state = ExpenseReportInteractionState::fromUserState($userState);
        $sourceCurrency = $state?->sourceCurrency();
        $rate = $state?->manualRate();
        if (
            $requirement === null
            || $state?->step !== ExpenseReportInteractionState::CONFIRM_MANUAL_RATE
            || $state->sessionId() !== $session->id
            || $sourceCurrency !== (string) $requirement->sourceCurrency
            || $rate === null
        ) {
            $this->renderChoices($context, $session, $messageId, $session->unavailableCurrencies);

            return;
        }
        $view = $this->reports->setRateChoice(
            $session->id,
            $session->familyId,
            $session->requestedByUserId,
            $session->revision,
            ExpenseReportRateChoice::manual(
                $requirement->sourceCurrency,
                $session->reportingCurrency,
                $this->rateParser->parse($rate),
            ),
        );
        $updated = $this->presenter->present($view, $context, $session->timeGroupingExplicit);
        $this->renderChoices($context, $updated, $messageId, $updated->unavailableCurrencies);
    }

    private function goBack(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        ?UserInteractionState $userState,
    ): void {
        $state = ExpenseReportInteractionState::fromUserState($userState);
        if ($state === null) {
            $this->settingsFlow->render($context, $session, $messageId);

            return;
        }
        if (in_array($state->step, [
            ExpenseReportInteractionState::AWAIT_MANUAL_RATE,
            ExpenseReportInteractionState::CONFIRM_MANUAL_RATE,
        ], true)) {
            $this->renderChoices($context, $session, $messageId, $session->unavailableCurrencies);

            return;
        }
        $this->settingsFlow->render($context, $session, $messageId);
    }

    private function generate(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        ?UserInteractionState $userState,
    ): void {
        $requirements = $this->requirementsFinder->find($session);
        if ($requirements->expenseCount === 0 || (
            $userState?->step === ExpenseReportInteractionState::SETTINGS
            && $requirements->requirements !== []
        )) {
            if ($requirements->requirements !== []) {
                $this->renderChoices($context, $session, $messageId);
            } else {
                $this->settingsFlow->render($context, $session, $messageId);
            }

            return;
        }
        $this->startGeneration(
            $context,
            $session,
            $messageId,
            retry: $session->status === ExpenseReportStatus::FAILED,
        );
    }

    /** @param array<string, mixed> $extraData */
    private function saveState(
        TelegramFamilyMemberContext $context,
        string $step,
        ExpenseReportSession $session,
        int $messageId,
        array $extraData = [],
    ): void {
        $this->presenter->saveInteraction($context, $session, $step, $messageId, $extraData);
    }
}
