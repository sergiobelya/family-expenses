<?php

namespace App\Reporting\Application\Message;

use App\Core\Application\Message\AsyncCommandHandlerInterface;
use App\Reporting\Application\Settings\ExpenseReportFamilySettings;
use App\Reporting\Application\Settings\ExpenseReportFamilySettingsProviderInterface;
use App\Reporting\Application\Service\ExpenseReportGenerationProcessorInterface;
use App\Reporting\Domain\Entity\ExpenseReport;
use App\Reporting\Domain\Repository\ExpenseReportRepositoryInterface;
use App\Reporting\Domain\ValueObject\ExpenseReportFailureReason;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationResult;
use Psr\Clock\ClockInterface;
use InvalidArgumentException;

final readonly class GenerateExpenseReportHandler implements AsyncCommandHandlerInterface
{
    public function __construct(
        private ExpenseReportRepositoryInterface $reports,
        private ExpenseReportFamilySettingsProviderInterface $familySettings,
        private ExpenseReportGenerationProcessorInterface $processor,
        private ClockInterface $clock,
    ) {}

    #[\Override]
    public function supports(string $commandType): bool
    {
        return $commandType === GenerateExpenseReportMessage::TYPE;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    #[\Override]
    public function prepare(array $payload, string $idempotencyKey): array
    {
        $message = GenerateExpenseReportMessage::fromPayload($payload);
        if ($message->idempotencyKey() !== $idempotencyKey) {
            throw new InvalidArgumentException('Expense report idempotency key does not match the command.');
        }

        $report = $this->reports->find($message->familyId, $message->requestedByUserId, $message->reportId);
        if (
            $report === null
            || $report->getStatus() !== ExpenseReportStatus::GENERATING
            || $report->getRevision() !== $message->generationRevision
        ) {
            return $this->prepared($message, ExpenseReportProcessingStatus::SESSION_CHANGED);
        }

        $settings = $this->familySettings->findForUser($message->familyId, $message->requestedByUserId);
        if ($settings === null) {
            return $this->prepared($message, ExpenseReportProcessingStatus::ACCESS_REVOKED);
        }
        if (!$this->settingsMatch($settings, $report)) {
            return $this->prepared($message, ExpenseReportProcessingStatus::SETTINGS_CHANGED);
        }

        $outcome = $this->processor->generate($report->generationSnapshot());

        return $this->prepared($message, $outcome->status, $outcome->calculationResult, $outcome->unavailableCurrencies);
    }

    /**
     * @param array<string, mixed> $preparedData
     * @return array<string, mixed>
     */
    #[\Override]
    public function commit(array $preparedData, string $idempotencyKey): array
    {
        $request = $preparedData['request'] ?? null;
        $outcomePayload = $preparedData['outcome'] ?? null;
        if (!is_array($request) || !is_array($outcomePayload)) {
            throw new InvalidArgumentException('Invalid prepared expense report command data.');
        }
        $message = GenerateExpenseReportMessage::fromPayload($request);
        $statusValue = $outcomePayload['status'] ?? null;
        $unavailable = $outcomePayload['unavailable_currencies'] ?? null;
        $status = is_string($statusValue) ? ExpenseReportProcessingStatus::tryFrom($statusValue) : null;
        $calculationResult = $preparedData['calculation_result'] ?? null;
        if (
            $status === null
            || !is_array($unavailable)
            || ($calculationResult !== null && !$calculationResult instanceof ExpenseReportCalculationResult)
        ) {
            throw new InvalidArgumentException('Invalid prepared expense report outcome.');
        }

        $report = $this->reports->find($message->familyId, $message->requestedByUserId, $message->reportId);
        if (
            $report === null
            || $report->getStatus() !== ExpenseReportStatus::GENERATING
            || $report->getRevision() !== $message->generationRevision
            || $message->idempotencyKey() !== $idempotencyKey
        ) {
            return ['status' => ExpenseReportProcessingStatus::SESSION_CHANGED->value, 'unavailable_currencies' => []];
        }
        if (
            $status === ExpenseReportProcessingStatus::SESSION_EXPIRED
            || $status === ExpenseReportProcessingStatus::SESSION_CHANGED
        ) {
            return ['status' => $status->value, 'unavailable_currencies' => []];
        }

        $settings = $this->familySettings->findForUser($message->familyId, $message->requestedByUserId);
        if ($settings === null) {
            $status = ExpenseReportProcessingStatus::ACCESS_REVOKED;
            $report->markFailed(ExpenseReportFailureReason::ACCESS_REVOKED, $this->clock->now());
        } elseif (!$this->settingsMatch($settings, $report)) {
            $status = ExpenseReportProcessingStatus::SETTINGS_CHANGED;
            $report->returnToDraft($this->clock->now());
        } elseif ($status === ExpenseReportProcessingStatus::GENERATED) {
            $report->markGenerated(
                $calculationResult ?? throw new InvalidArgumentException('Missing report calculation result.'),
                $this->clock->now(),
            );
        } elseif ($status === ExpenseReportProcessingStatus::RATE_UNAVAILABLE) {
            $report->returnToDraft($this->clock->now());
        }

        if (!$this->reports->save($report, $message->generationRevision)) {
            return ['status' => ExpenseReportProcessingStatus::SESSION_CHANGED->value, 'unavailable_currencies' => []];
        }

        return ['status' => $status->value, 'unavailable_currencies' => $unavailable];
    }

    /**
     * @param list<\App\Core\Domain\ValueObject\CurrencyCode> $unavailableCurrencies
     * @return array<string, mixed>
     */
    private function prepared(
        GenerateExpenseReportMessage $message,
        ExpenseReportProcessingStatus $status,
        ?ExpenseReportCalculationResult $calculationResult = null,
        array $unavailableCurrencies = [],
    ): array {
        return [
            'request' => $message->toPayload(),
            'calculation_result' => $calculationResult,
            'outcome' => [
                'status' => $status->value,
                'unavailable_currencies' => array_map(
                    static fn($currency): string => (string) $currency,
                    $unavailableCurrencies,
                ),
            ],
        ];
    }

    private function settingsMatch(ExpenseReportFamilySettings $current, ExpenseReport $report): bool
    {
        $snapshot = $report->getSettings();

        return $current->reportingCurrency->equals($snapshot->reportingCurrency)
            && (string) $current->timezone === (string) $snapshot->timezone
            && $current->providerId === $snapshot->rateProviderId;
    }
}
