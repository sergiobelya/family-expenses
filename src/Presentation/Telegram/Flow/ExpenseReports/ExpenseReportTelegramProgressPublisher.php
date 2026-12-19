<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Reporting\Application\Service\ExpenseReportGenerationProgressPublisherInterface;
use App\Reporting\Application\Session\ExpenseReportSession;
use App\Reporting\Application\Session\ExpenseReportSessionService;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class ExpenseReportTelegramProgressPublisher implements ExpenseReportGenerationProgressPublisherInterface
{
    public function __construct(
        private ExpenseReportSessionService $sessions,
        private ExpenseReportResultScreen $screen,
        private LoggerInterface $logger,
    ) {}

    #[\Override]
    public function generationStarted(ExpenseReportSession $session): void
    {
        $updated = $this->sessions->markGenerationStarted($session);
        if ($updated === null) {
            return;
        }
        $messageId = $updated->progressMessageId;
        if ($messageId === null) {
            return;
        }

        try {
            $messageId = $this->screen->showProgress($updated, $messageId);
            $this->sessions->updateProgressMessageId($updated, $messageId);
        } catch (Throwable $exception) {
            $this->logger->warning('Failed to update expense report progress card.', [
                'session_id' => $updated->id,
                'exception' => $exception,
            ]);
        }
    }
}
