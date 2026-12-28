<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Presentation\Telegram\Interaction\UserInteractionStateRepositoryInterface;
use App\Presentation\Telegram\Inbox\TelegramChatFenceCoordinatorInterface;
use App\Reporting\Application\Result\ExpenseReportView;
use App\Reporting\Application\Service\ExpenseReportGenerationProgressPublisherInterface;
use App\Reporting\Application\Api\ExpenseReportServiceInterface;
use App\Reporting\Domain\Entity\ExpenseReportGenerationSnapshot;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class ExpenseReportTelegramProgressPublisher implements ExpenseReportGenerationProgressPublisherInterface
{
    public function __construct(
        private ExpenseReportServiceInterface $reports,
        private RedisExpenseReportTelegramStateRepository $telegramStates,
        private UserInteractionStateRepositoryInterface $stateRepository,
        private TelegramChatFenceCoordinatorInterface $chatFenceCoordinator,
        private ExpenseReportSessionPresenterInterface $presenter,
        private ExpenseReportResultScreen $screen,
        private LoggerInterface $logger,
    ) {}

    #[\Override]
    public function generationStarted(ExpenseReportGenerationSnapshot $snapshot): void
    {
        $telegramState = $this->telegramStates->find((string) $snapshot->reportId, (string) $snapshot->requestedByUserId);
        if ($telegramState === null || $telegramState->progressMessageId === null) {
            return;
        }

        $fenceLease = $this->chatFenceCoordinator->tryEnter(
            $telegramState->chatId,
            $telegramState->telegramUserId,
        );
        if ($fenceLease === null) {
            return;
        }

        try {
            $latestTelegramState = $this->telegramStates->find(
                (string) $snapshot->reportId,
                (string) $snapshot->requestedByUserId,
            );
            if (
                $latestTelegramState === null
                || $latestTelegramState->chatId !== $telegramState->chatId
                || $latestTelegramState->telegramUserId !== $telegramState->telegramUserId
                || $latestTelegramState->progressMessageId === null
            ) {
                return;
            }

            $interactionState = $this->stateRepository->get($latestTelegramState->telegramUserId);
            $interaction = ExpenseReportInteractionState::fromUserState($interactionState);
            if ($interaction === null || $interaction->sessionId() !== (string) $snapshot->reportId) {
                return;
            }

            $view = $this->reports->find(
                (string) $snapshot->reportId,
                $snapshot->familyId,
                $snapshot->requestedByUserId,
            );
            if ($view === null) {
                return;
            }
            $session = $this->presenter->presentForDelivery($view, $latestTelegramState, $interactionState);
            try {
                $messageId = $this->screen->showProgress($session, $latestTelegramState->progressMessageId);
                $this->presenter->saveDeliveryInteraction(
                    $latestTelegramState,
                    $session,
                    ExpenseReportInteractionState::PROCESSING,
                    $messageId,
                    ['generation_stage' => ExpenseReportGenerationStage::GENERATING->value],
                );
            } catch (Throwable $exception) {
                $this->logger->warning('Failed to update expense report progress card.', [
                    'report_id' => (string) $snapshot->reportId,
                    'exception' => $exception,
                ]);
            }
        } finally {
            $this->chatFenceCoordinator->release($fenceLease);
        }
    }
}
