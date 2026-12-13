<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Infrastructure\Persistence\Redis\UserInteractionState;
use App\Core\Infrastructure\Persistence\Redis\UserInteractionStateRepository;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Flow\Expense\ManualExpenseRateParser;
use App\Reporting\Application\Projection\ExpenseReportRateRequirement;
use App\Reporting\Application\Session\ExpenseReportRateChoice;
use App\Reporting\Application\Session\ExpenseReportSession;
use App\Reporting\Application\Session\ExpenseReportSessionService;
use Throwable;

final readonly class ExpenseReportRateChoiceFlow
{
    public function __construct(
        private ExpenseReportSessionService $sessions,
        private ExpenseReportRateRequirementsFinder $requirementsFinder,
        private ExpenseReportScreen $screen,
        private ManualExpenseRateParser $rateParser,
        private UserInteractionStateRepository $interactionStates,
        private ExpenseReportSettingsFlow $settingsFlow,
    ) {}

    public function handleCallback(
        string $action,
        ?string $value,
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        ?UserInteractionState $userState,
    ): bool {
        switch ($action) {
            case 'r':
                $this->renderChoices($context, $session, $messageId);

                return true;
            case 'a':
                $this->selectAutomatic($context, $session, $messageId, $value);

                return true;
            case 'm':
            case 'me':
                $this->beginManualRate($context, $session, $messageId, $value);

                return true;
            case 'mc':
                $this->confirmManualRate($context, $session, $messageId, $value, $userState);

                return true;
            case 'aa':
                $this->selectAutomaticForAll($context, $session, $messageId);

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

    public function handleText(
        string $text,
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ExpenseReportInteractionState $state,
    ): void {
        $requirement = $this->requirement($session, $state->sourceCurrency());
        if ($requirement === null) {
            $this->renderChoices($context, $session, $state->messageId());

            return;
        }
        try {
            $rate = (string) $this->rateParser->parse($text);
        } catch (\InvalidArgumentException) {
            $messageId = $this->screen->showManualRatePrompt(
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
                ['source_currency' => (string) $requirement->sourceCurrency],
            );

            return;
        }

        $messageId = $this->screen->showManualRateConfirmation(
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
            ['source_currency' => (string) $requirement->sourceCurrency, 'manual_rate' => $rate],
        );
    }

    public function renderChoices(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ?int $messageId,
    ): void {
        $requirements = $this->requirementsFinder->find($session);
        if ($requirements->requirements === []) {
            $this->settingsFlow->render($context, $session, $messageId);

            return;
        }
        $messageId = $this->screen->showRateChoices($context, $session, $requirements, $messageId);
        $this->saveState($context, ExpenseReportInteractionState::RATE_CHOICES, $session, $messageId);
    }

    private function selectAutomatic(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        ?string $currency,
    ): void {
        $requirement = $this->requirement($session, $currency);
        if ($requirement === null) {
            $this->renderChoices($context, $session, $messageId);

            return;
        }
        $updated = $this->sessions->setRateChoice(
            $session->id,
            $session->familyId,
            $session->requestedByUserId,
            $session->privateChatId,
            $session->revision,
            ExpenseReportRateChoice::automatic($requirement->sourceCurrency, $session->reportingCurrency),
        );
        $this->renderChoices($context, $updated, $messageId);
    }

    private function beginManualRate(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        ?string $currency,
    ): void {
        $requirement = $this->requirement($session, $currency);
        if ($requirement === null) {
            $this->renderChoices($context, $session, $messageId);

            return;
        }
        $messageId = $this->screen->showManualRatePrompt($context, $session, $requirement, $messageId);
        $this->saveState(
            $context,
            ExpenseReportInteractionState::AWAIT_MANUAL_RATE,
            $session,
            $messageId,
            ['source_currency' => (string) $requirement->sourceCurrency],
        );
    }

    private function confirmManualRate(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        ?string $currency,
        ?UserInteractionState $userState,
    ): void {
        $requirement = $this->requirement($session, $currency);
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
            $this->renderChoices($context, $session, $messageId);

            return;
        }
        $updated = $this->sessions->setRateChoice(
            $session->id,
            $session->familyId,
            $session->requestedByUserId,
            $session->privateChatId,
            $session->revision,
            ExpenseReportRateChoice::manual(
                $requirement->sourceCurrency,
                $session->reportingCurrency,
                $this->rateParser->parse($rate),
            ),
        );
        $this->renderChoices($context, $updated, $messageId);
    }

    private function selectAutomaticForAll(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
    ): void {
        $choices = array_map(
            static fn(ExpenseReportRateRequirement $requirement): ExpenseReportRateChoice => ExpenseReportRateChoice::automatic(
                $requirement->sourceCurrency,
                $session->reportingCurrency,
            ),
            $this->requirementsFinder->find($session)->requirements,
        );
        $updated = $this->sessions->setRateChoices(
            $session->id,
            $session->familyId,
            $session->requestedByUserId,
            $session->privateChatId,
            $session->revision,
            $choices,
        );
        $this->renderChoices($context, $updated, $messageId);
    }

    private function goBack(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        ?UserInteractionState $userState,
    ): void {
        $state = ExpenseReportInteractionState::fromUserState($userState);
        if (in_array($state?->step, [
            ExpenseReportInteractionState::AWAIT_MANUAL_RATE,
            ExpenseReportInteractionState::CONFIRM_MANUAL_RATE,
        ], true)) {
            $this->renderChoices($context, $session, $messageId);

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
        $this->sessions->generate($session->id, $session->familyId, $session->requestedByUserId, $session->privateChatId);
        $messageId = $this->screen->showProgress($context, $messageId);
        $this->saveState($context, ExpenseReportInteractionState::PROCESSING, $session, $messageId);
    }

    private function requirement(ExpenseReportSession $session, ?string $currency): ?ExpenseReportRateRequirement
    {
        if ($currency === null) {
            return null;
        }
        try {
            $sourceCurrency = CurrencyCode::fromString($currency);
        } catch (Throwable) {
            return null;
        }
        foreach ($this->requirementsFinder->find($session)->requirements as $requirement) {
            if ($requirement->sourceCurrency->equals($sourceCurrency)) {
                return $requirement;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $extraData */
    private function saveState(
        TelegramFamilyMemberContext $context,
        string $step,
        ExpenseReportSession $session,
        int $messageId,
        array $extraData = [],
    ): void {
        $this->interactionStates->set(new UserInteractionState(
            $context->telegramUserId,
            ExpenseReportInteractionState::FLOW,
            $step,
            array_merge([
                'session_id' => $session->id,
                'chat_id' => $context->chatId,
                'message_id' => $messageId,
            ], $extraData),
        ));
    }
}
