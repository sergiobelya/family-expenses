<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Domain\ValueObject\Timezone;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\TelegramUpdateIdempotencyKey;
use App\Reporting\Application\Api\ExpenseReportServiceInterface;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use InvalidArgumentException;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseReportSettingsFlow implements ExpenseReportSettingsFlowInterface
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private ExpenseReportServiceInterface $reports,
        private ExpenseReportSessionPresenterInterface $presenter,
        private ExpenseReportPeriodParser $periodParser,
        private ExpenseReportMonthPicker $monthPicker,
        private ExpenseReportRateRequirementsFinder $requirementsFinder,
        private ExpenseReportScreen $screen,
        private TranslatorInterface $translator,
    ) {}

    #[\Override]
    public function start(TelegramFamilyMemberContext $context, int $updateId): void
    {
        if ($context->chatId !== $context->telegramUserId) {
            $this->telegramClient->sendMessage(
                $context->chatId,
                $this->trans('expense.report.private_chat_required', $context),
            );

            return;
        }

        $period = $this->periodParser->currentMonth(Timezone::fromString($context->activeFamily->timezone));
        $report = $this->reports->create(
            $context->activeFamily->familyId,
            $context->user->getId(),
            $period->start,
            $period->end,
            ReportTimeGrouping::DAY,
            idempotencyKey: TelegramUpdateIdempotencyKey::forUpdate($updateId, 'reports.create'),
        );
        $session = $this->presenter->present($report, $context, false);
        $this->render($context, $session, null);
    }

    #[\Override]
    public function startFrom(TelegramFamilyMemberContext $context, ExpenseReportSession $source, int $updateId): void
    {
        $report = $this->reports->createFrom(
            \App\Reporting\Domain\ValueObject\ExpenseReportId::fromString($source->id),
            $source->familyId,
            $context->user->getId(),
            $source->revision,
            TelegramUpdateIdempotencyKey::forUpdate($updateId, 'reports.create_from'),
        );
        $this->render($context, $this->presenter->present($report, $context, true), null);
    }

    #[\Override]
    public function handleCallback(
        string $action,
        ?string $value,
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        ?UserInteractionState $userState = null,
    ): bool {
        switch ($action) {
            case 't':
                $period = $this->periodParser->currentMonth(Timezone::fromString($context->activeFamily->timezone));
                $this->render($context, $this->update($context, $session, $period->start, $period->end), $messageId);

                return true;
            case 'mo':
                $this->monthPicker->open($context, $session, $messageId, ExpenseReportInteractionState::MONTH_PICKER);

                return true;
            case 'mr':
                $this->monthPicker->open($context, $session, $messageId, ExpenseReportInteractionState::MONTH_RANGE_START);

                return true;
            case 'd':
                $messageId = $this->screen->showPeriodPrompt(
                    $context,
                    $session,
                    $messageId,
                    'expense.report.exact_dates_prompt',
                );
                $this->saveState($context, ExpenseReportInteractionState::AWAIT_EXACT_DATES, $session, $messageId);

                return true;
            case 'g':
                $this->selectGrouping($context, $session, $messageId, $value);

                return true;
            case 's':
                $this->toggleGrouping($context, $session, $messageId, true);

                return true;
            case 'c':
                $this->toggleGrouping($context, $session, $messageId, false);

                return true;
            case 'p':
            case 'y':
                $period = $this->monthPicker->handleCallback(
                    $action,
                    $value,
                    $context,
                    $session,
                    $messageId,
                    $userState,
                );
                if ($period !== null) {
                    $this->render($context, $this->update($context, $session, $period->start, $period->end), $messageId);
                }

                return true;
            case 'b':
                if (!$this->monthPicker->handleBack($context, $session, $messageId, $userState)) {
                    $state = ExpenseReportInteractionState::fromUserState($userState);
                    if ($state === null || !in_array($state->step, [
                        ExpenseReportInteractionState::MONTH_PICKER,
                        ExpenseReportInteractionState::MONTH_RANGE_START,
                        ExpenseReportInteractionState::AWAIT_EXACT_DATES,
                    ], true)) {
                        return false;
                    }
                    $this->render($context, $session, $messageId);
                }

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
        try {
            $period = $this->periodParser->parseExactDates(
                $text,
                Timezone::fromString($context->activeFamily->timezone),
            );
        } catch (InvalidArgumentException) {
            $messageId = $this->screen->showPeriodPrompt(
                $context,
                $session,
                $state->messageId(),
                'expense.report.exact_dates_prompt',
                'expense.report.invalid_period',
            );
            $this->saveState($context, $state->step, $session, $messageId);

            return;
        }

        $this->render(
            $context,
            $this->update($context, $session, $period->start, $period->end),
            $state->messageId(),
        );
    }

    #[\Override]
    public function render(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ?int $messageId,
    ): int {
        $currentMonth = $this->periodParser->currentMonth(Timezone::fromString($context->activeFamily->timezone));
        $messageId = $this->screen->showSettings(
            $context,
            $session,
            $this->requirementsFinder->find($session),
            $messageId,
            $session->periodStart->format('Y-m-d') === $currentMonth->start->format('Y-m-d')
                && $session->periodEnd->format('Y-m-d') === $currentMonth->end->format('Y-m-d'),
        );
        $this->presenter->saveInteraction($context, $session, ExpenseReportInteractionState::SETTINGS, $messageId);

        return $messageId;
    }

    private function selectGrouping(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        ?string $value,
    ): void {
        $grouping = $value === null ? null : ReportTimeGrouping::tryFrom($value);
        if ($grouping === null) {
            $this->render($context, $session, $messageId);

            return;
        }
        $this->render($context, $this->update(
            $context,
            $session,
            $session->periodStart,
            $session->periodEnd,
            timeGrouping: $grouping,
            timeGroupingExplicit: true,
        ), $messageId);
    }

    private function toggleGrouping(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $messageId,
        bool $toggleStore,
    ): void {
        $this->render($context, $this->update(
            $context,
            $session,
            $session->periodStart,
            $session->periodEnd,
            groupByStore: $toggleStore ? !$session->groupByStore : $session->groupByStore,
            groupByCategory: $toggleStore ? $session->groupByCategory : !$session->groupByCategory,
        ), $messageId);
    }


    private function update(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd,
        ?ReportTimeGrouping $timeGrouping = null,
        ?bool $groupByStore = null,
        ?bool $groupByCategory = null,
        ?bool $timeGroupingExplicit = null,
    ): ExpenseReportSession {
        $report = $this->reports->updateSettings(
            $session->id,
            $session->familyId,
            $session->requestedByUserId,
            $session->revision,
            $periodStart,
            $periodEnd,
            $timeGrouping ?? $session->timeGrouping,
            $groupByStore ?? $session->groupByStore,
            $groupByCategory ?? $session->groupByCategory,
        );
        return $this->presenter->present(
            $report,
            $context,
            $timeGroupingExplicit ?? $session->timeGroupingExplicit,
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

    private function trans(string $key, TelegramFamilyMemberContext $context): string
    {
        return $this->translator->trans($key, [], null, $context->language);
    }
}
