<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Reporting\Application\Message\GenerateExpenseReportMessage;
use App\Reporting\Application\Session\ExpenseReportAggregateSerializer;
use App\Reporting\Application\Session\ExpenseReportGenerationOutcome;
use App\Reporting\Application\Session\ExpenseReportGenerationStatus;
use App\Reporting\Application\Session\ExpenseReportSession;
use App\Reporting\Application\Session\ExpenseReportSessionService;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class ExpenseReportOutcomeDelivery implements ExpenseReportOutcomeDeliveryInterface
{
    public function __construct(
        private CommandExecutionStoreInterface $executions,
        private ExpenseReportSessionService $sessions,
        private ExpenseReportAggregateSerializer $aggregateSerializer,
        private ExpenseReportResultScreen $resultScreen,
        private ExpenseReportRateRequirementsFinder $requirementsFinder,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    public function deliverByIdempotencyKey(string $idempotencyKey): void
    {
        $execution = $this->executions->findByIdempotencyKey($idempotencyKey);
        if ($execution !== null) {
            $this->deliver($execution);
        }
    }

    #[\Override]
    public function deliverPendingForChat(int $chatId): bool
    {
        $delivered = false;
        $executions = $this->executions->findUndeliveredForCommandAndChat(GenerateExpenseReportMessage::TYPE, $chatId);
        foreach ($executions as $execution) {
            $delivered = $this->deliver($execution) || $delivered;
        }

        return $delivered;
    }

    #[\Override]
    public function deliverCurrent(ExpenseReportSession $session): bool
    {
        if ($session->generationKey === null) {
            return false;
        }
        $execution = $this->executions->findByIdempotencyKey($session->generationKey);
        if ($execution === null || $execution->status === CommandExecutionStatus::PENDING) {
            return false;
        }

        return $this->deliver($execution);
    }

    private function deliver(CommandExecution $execution): bool
    {
        if (
            $execution->commandType !== GenerateExpenseReportMessage::TYPE
            || $execution->deliveredAt !== null
            || $execution->status === CommandExecutionStatus::PENDING
        ) {
            return $execution->deliveredAt !== null;
        }

        try {
            $message = GenerateExpenseReportMessage::fromPayload($execution->requestPayload);
            $session = $this->sessions->find(
                $message->sessionId,
                $message->familyId,
                $message->requestedByUserId,
                $message->privateChatId,
            );
            if ($session === null || !$this->isCurrent($execution, $message, $session)) {
                $this->markDelivered($execution);

                return false;
            }

            $messageId = $this->currentProgressMessageId($session);
            if ($execution->status === CommandExecutionStatus::FAILED) {
                $hasRateChoices = $this->requirementsFinder->find($session)->requirements !== [];
                $this->showFailure($session, $messageId, 'expense.report.technical_failure', true, $hasRateChoices);
                $this->markDelivered($execution);

                return true;
            }

            $this->deliverOutcome($execution, $session, $messageId);
            $this->markDelivered($execution);

            return true;
        } catch (NotFamilyMemberException) {
            $this->markDelivered($execution);

            return true;
        } catch (Throwable $exception) {
            $this->logger->error('Failed to deliver expense report outcome.', [
                'idempotency_key' => $execution->idempotencyKey,
                'exception' => $exception,
            ]);

            return false;
        }
    }

    private function deliverOutcome(
        CommandExecution $execution,
        ExpenseReportSession $session,
        ?int $messageId,
    ): void {
        $payload = $execution->outcomePayload;
        if ($payload === null) {
            throw new \UnexpectedValueException('Expense report execution has no outcome payload.');
        }
        $outcome = ExpenseReportGenerationOutcome::fromPayload($payload, $this->aggregateSerializer);

        match ($outcome->status) {
            ExpenseReportGenerationStatus::GENERATED => $this->deliverGenerated($session, $outcome, $messageId),
            ExpenseReportGenerationStatus::RATE_UNAVAILABLE => $this->deliverRateUnavailable($session, $outcome, $messageId),
            ExpenseReportGenerationStatus::SETTINGS_CHANGED => $this->showFailure(
                $session,
                $messageId,
                'expense.report.settings_changed',
                false,
            ),
            ExpenseReportGenerationStatus::ACCESS_REVOKED,
            ExpenseReportGenerationStatus::SESSION_EXPIRED,
            ExpenseReportGenerationStatus::SESSION_CHANGED => null,
        };
    }

    private function deliverGenerated(
        ExpenseReportSession $session,
        ExpenseReportGenerationOutcome $outcome,
        ?int $messageId,
    ): void {
        if ($outcome->aggregate === null) {
            throw new \UnexpectedValueException('Generated expense report outcome has no aggregate.');
        }
        if ($session->result === null) {
            throw new \UnexpectedValueException('Generated report result was not persisted to its session.');
        }
        $messageId = $this->resultScreen->showReport($session, $session->result, 0, $messageId);
        $this->storeProgressMessageId($session, $messageId);
    }

    private function deliverRateUnavailable(
        ExpenseReportSession $session,
        ExpenseReportGenerationOutcome $outcome,
        ?int $messageId,
    ): void {
        $currencies = array_map(static fn($currency): string => (string) $currency, $outcome->unavailableCurrencies);
        $session = $this->sessions->saveUnavailableCurrencies($session, $currencies);
        if ($session === null) {
            return;
        }
        $requirements = $this->requirementsFinder->find($session);
        $messageId = $this->resultScreen->showUnavailableChoices($session, $requirements, $currencies, $messageId);
        $this->storeProgressMessageId($session, $messageId);
    }

    private function showFailure(
        ExpenseReportSession $session,
        ?int $messageId,
        string $messageKey,
        bool $retryable = true,
        bool $hasRateChoices = false,
    ): void {
        $messageId = $this->resultScreen->showFailure($session, $messageId, $messageKey, $retryable, $hasRateChoices);
        $this->storeProgressMessageId($session, $messageId);
    }

    private function isCurrent(
        CommandExecution $execution,
        GenerateExpenseReportMessage $message,
        ExpenseReportSession $session,
    ): bool {
        return $session->generationKey === $execution->idempotencyKey
            && $session->revision === $message->sessionRevision;
    }

    private function currentProgressMessageId(ExpenseReportSession $session): ?int
    {
        return $session->progressMessageId;
    }

    private function storeProgressMessageId(ExpenseReportSession $session, int $messageId): void
    {
        $this->sessions->updateProgressMessageId($session, $messageId);
    }

    private function markDelivered(CommandExecution $execution): void
    {
        $this->executions->markDelivered($execution->idempotencyKey, $this->clock->now());
    }
}
