<?php

namespace App\Reporting\Application\Message;

use App\Core\Application\Message\AsyncCommandHandlerInterface;
use App\Reporting\Application\Settings\ExpenseReportFamilySettingsProviderInterface;
use App\Reporting\Application\Session\ExpenseReportAggregateSerializer;
use App\Reporting\Application\Session\ExpenseReportGenerationOutcome;
use App\Reporting\Application\Session\ExpenseReportGenerationStatus;
use App\Reporting\Application\Session\ExpenseReportSessionRepositoryInterface;
use App\Reporting\Application\Service\ExpenseReportGenerationProcessorInterface;
use InvalidArgumentException;

final readonly class GenerateExpenseReportHandler implements AsyncCommandHandlerInterface
{
    public function __construct(
        private ExpenseReportSessionRepositoryInterface $sessions,
        private ExpenseReportFamilySettingsProviderInterface $familySettings,
        private ExpenseReportGenerationProcessorInterface $processor,
        private ExpenseReportAggregateSerializer $aggregateSerializer,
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
        $session = $this->sessions->find(
            $message->sessionId,
            $message->familyId,
            $message->requestedByUserId,
            $message->privateChatId,
        );
        if ($session === null) {
            $outcome = new ExpenseReportGenerationOutcome(ExpenseReportGenerationStatus::SESSION_EXPIRED);

            return $this->prepared($message, null, $outcome);
        }
        if ($session->revision !== $message->sessionRevision) {
            return $this->prepared(
                $message,
                null,
                new ExpenseReportGenerationOutcome(ExpenseReportGenerationStatus::SESSION_CHANGED),
            );
        }
        if ($session->generationKey !== null && $session->generationKey !== $idempotencyKey) {
            return $this->prepared(
                $message,
                null,
                new ExpenseReportGenerationOutcome(ExpenseReportGenerationStatus::SESSION_CHANGED),
            );
        }

        $settings = $this->familySettings->findForUser($message->familyId, $message->requestedByUserId);
        if ($settings === null) {
            return $this->prepared(
                $message,
                null,
                new ExpenseReportGenerationOutcome(ExpenseReportGenerationStatus::ACCESS_REVOKED),
            );
        }
        if (!$settings->reportingCurrency->equals($session->reportingCurrency)) {
            return $this->prepared(
                $message,
                $settings->providerId,
                new ExpenseReportGenerationOutcome(ExpenseReportGenerationStatus::SETTINGS_CHANGED),
                (string) $settings->reportingCurrency,
                (string) $settings->timezone,
            );
        }

        $outcome = $this->processor->generate($session, $settings->providerId, $settings->timezone);

        return $this->prepared(
            $message,
            $settings->providerId,
            $outcome,
            (string) $settings->reportingCurrency,
            (string) $settings->timezone,
        );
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
        $outcome = ExpenseReportGenerationOutcome::fromPayload($outcomePayload, $this->aggregateSerializer);
        $session = $this->sessions->find(
            $message->sessionId,
            $message->familyId,
            $message->requestedByUserId,
            $message->privateChatId,
        );
        if ($session === null) {
            return $this->statusOutcome(ExpenseReportGenerationStatus::SESSION_EXPIRED, $outcome);
        }
        if ($session->revision !== $message->sessionRevision || ($session->generationKey !== null && $session->generationKey !== $idempotencyKey)) {
            return $this->statusOutcome(ExpenseReportGenerationStatus::SESSION_CHANGED, $outcome);
        }

        $settings = $this->familySettings->findForUser($message->familyId, $message->requestedByUserId);
        if ($settings === null) {
            return $this->statusOutcome(ExpenseReportGenerationStatus::ACCESS_REVOKED, $outcome);
        }
        if (
            !$settings->reportingCurrency->equals($session->reportingCurrency)
            || (array_key_exists('provider_id', $preparedData) && $settings->providerId !== $preparedData['provider_id'])
            || (array_key_exists('timezone', $preparedData) && $preparedData['timezone'] !== null && (string) $settings->timezone !== $preparedData['timezone'])
        ) {
            return $this->statusOutcome(ExpenseReportGenerationStatus::SETTINGS_CHANGED, $outcome);
        }

        return $outcome->toPayload($this->aggregateSerializer);
    }

    /** @return array<string, mixed> */
    private function prepared(
        GenerateExpenseReportMessage $message,
        ?string $providerId,
        ExpenseReportGenerationOutcome $outcome,
        ?string $reportingCurrency = null,
        ?string $timezone = null,
    ): array {
        $outcome = $outcome->withRateContext($providerId, $timezone);

        return [
            'request' => $message->toPayload(),
            'provider_id' => $providerId,
            'reporting_currency' => $reportingCurrency,
            'timezone' => $timezone,
            'outcome' => $outcome->toPayload($this->aggregateSerializer),
        ];
    }

    /** @return array<string, mixed> */
    private function statusOutcome(
        ExpenseReportGenerationStatus $status,
        ExpenseReportGenerationOutcome $previousOutcome,
    ): array {
        return (new ExpenseReportGenerationOutcome(
            $status,
            providerId: $previousOutcome->providerId,
            timezone: $previousOutcome->timezone,
        ))->toPayload($this->aggregateSerializer);
    }
}
