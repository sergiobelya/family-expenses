<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\Interaction\UserInteractionStateRepositoryInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Reporting\Application\Result\ExpenseReportView;
use App\Reporting\Domain\ValueObject\ExpenseReportId;

final readonly class ExpenseReportSessionPresenter implements ExpenseReportSessionPresenterInterface
{
    public function __construct(
        private UserInteractionStateRepositoryInterface $stateRepository,
        private RedisExpenseReportTelegramStateRepository $telegramStates,
    ) {}

    #[\Override]
    public function present(
        ExpenseReportView $report,
        TelegramFamilyMemberContext $context,
        ?bool $timeGroupingExplicit = null,
    ): ExpenseReportSession {
        $interactionState = $this->stateRepository->get($context->telegramUserId);
        if (
            $interactionState !== null
            && ($interactionState->data['report_id'] ?? null) !== (string) $report->id
        ) {
            $interactionState = null;
        }
        $telegramState = $this->telegramStates->find((string) $report->id, (string) $report->createdByUserId);
        $chatId = $telegramState === null ? $context->chatId : $telegramState->chatId;
        $language = $telegramState === null ? $context->language : $telegramState->language;
        $familyName = $telegramState === null ? $context->activeFamily->name : $telegramState->familyName;

        return $this->build(
            $report,
            $chatId,
            $language,
            $familyName,
            $interactionState,
            $telegramState?->progressMessageId,
            $timeGroupingExplicit,
        );
    }

    #[\Override]
    public function presentForDelivery(
        ExpenseReportView $report,
        ExpenseReportTelegramState $telegramState,
        ?UserInteractionState $interactionState,
    ): ExpenseReportSession {
        return $this->build(
            $report,
            $telegramState->chatId,
            $telegramState->language,
            $telegramState->familyName,
            $interactionState,
            $telegramState->progressMessageId,
            null,
        );
    }

    #[\Override]
    public function createRecoveryDeliveryState(
        ExpenseReportView $report,
        TelegramFamilyMemberContext $context,
    ): ?ExpenseReportTelegramState {
        if (
            !$report->familyId->equals($context->activeFamily->familyId)
            || !$report->createdByUserId->equals($context->user->getId())
        ) {
            return null;
        }

        return new ExpenseReportTelegramState(
            $report->id,
            $report->familyId,
            $report->createdByUserId,
            $context->telegramUserId,
            $context->chatId,
            $context->language,
            $context->activeFamily->name,
            null,
            $report->revision,
        );
    }

    /** @param array<string, mixed> $extraData */
    #[\Override]
    public function saveInteraction(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        string $step,
        int $messageId,
        array $extraData = [],
    ): void {
        $data = [
            'report_id' => $session->id,
            'family_id' => (string) $session->familyId,
            'user_id' => (string) $session->requestedByUserId,
            'chat_id' => $context->chatId,
            'message_id' => $messageId,
            'report_revision' => $session->revision,
            'time_grouping_explicit' => $session->timeGroupingExplicit,
            ...$extraData,
        ];
        $this->stateRepository->set(new UserInteractionState(
            $context->telegramUserId,
            ExpenseReportInteractionState::FLOW,
            $step,
            $data,
        ));
        $this->telegramStates->save(new ExpenseReportTelegramState(
            ExpenseReportId::fromString($session->id),
            $session->familyId,
            $session->requestedByUserId,
            $context->telegramUserId,
            $context->chatId,
            $context->language,
            $context->activeFamily->name,
            $messageId,
            $session->revision,
        ));
    }

    /** @param array<string, mixed> $extraData */
    #[\Override]
    public function saveDeliveryInteraction(
        ExpenseReportTelegramState $telegramState,
        ExpenseReportSession $session,
        string $step,
        int $messageId,
        array $extraData = [],
    ): void {
        $this->stateRepository->set(new UserInteractionState(
            $telegramState->telegramUserId,
            ExpenseReportInteractionState::FLOW,
            $step,
            [
                'report_id' => $session->id,
                'family_id' => (string) $session->familyId,
                'user_id' => (string) $session->requestedByUserId,
                'chat_id' => $telegramState->chatId,
                'message_id' => $messageId,
                'report_revision' => $session->revision,
                'time_grouping_explicit' => $session->timeGroupingExplicit,
                'generation_revision' => $session->generationRevision,
                ...$extraData,
            ],
        ));
        $this->telegramStates->save(new ExpenseReportTelegramState(
            $telegramState->reportId,
            $telegramState->familyId,
            $telegramState->userId,
            $telegramState->telegramUserId,
            $telegramState->chatId,
            $telegramState->language,
            $telegramState->familyName,
            $messageId,
            $session->revision,
        ));
    }

    private function build(
        ExpenseReportView $report,
        int $chatId,
        string $language,
        string $familyName,
        ?UserInteractionState $interactionState,
        ?int $progressMessageId,
        ?bool $timeGroupingExplicitOverride,
    ): ExpenseReportSession {
        $data = $interactionState === null ? [] : $interactionState->data;
        $generationStageValue = $data['generation_stage'] ?? null;
        $generationRevision = $data['generation_revision'] ?? null;
        $unavailable = $data['unavailable_currencies'] ?? [];

        return new ExpenseReportSession(
            (string) $report->id,
            $report->familyId,
            $report->createdByUserId,
            $chatId,
            $report->reportingCurrency,
            $report->periodStart,
            $report->periodEnd,
            $report->timeGrouping,
            $report->groupByStore,
            $report->groupByCategory,
            $report->revision,
            $report->rateChoices,
            $report->result,
            $timeGroupingExplicitOverride ?? (($data['time_grouping_explicit'] ?? false) === true),
            $familyName,
            $language,
            is_string($generationStageValue) ? ExpenseReportGenerationStage::tryFrom($generationStageValue) : null,
            $progressMessageId ?? self::readMessageId($data),
            is_array($unavailable) ? array_values(array_filter($unavailable, is_string(...))) : [],
            $report->status,
            is_int($generationRevision) ? $generationRevision : null,
        );
    }

    /** @param array<string, mixed> $data */
    private static function readMessageId(array $data): ?int
    {
        $messageId = $data['message_id'] ?? null;

        return is_int($messageId) && $messageId > 0 ? $messageId : null;
    }
}
