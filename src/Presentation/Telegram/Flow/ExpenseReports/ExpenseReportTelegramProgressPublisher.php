<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Presentation\Telegram\Interaction\UserInteractionStateRepositoryInterface;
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

        $view = $this->reports->find(
            (string) $snapshot->reportId,
            $snapshot->familyId,
            $snapshot->requestedByUserId,
        );
        if ($view === null) {
            return;
        }
        $session = $this->presenter->presentForDelivery(
            $view,
            $telegramState,
            $this->stateRepository->get($telegramState->telegramUserId),
        );

        try {
            $messageId = $this->screen->showProgress($session, $telegramState->progressMessageId);
            $this->presenter->saveDeliveryInteraction(
                $telegramState,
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
    }
}
