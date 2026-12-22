<?php

namespace App\Reporting\Domain\Entity;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationResult;
use App\Reporting\Domain\Exception\ExpenseReportError;
use App\Reporting\Domain\Exception\InvalidExpenseReportException;
use App\Reporting\Domain\ValueObject\ExpenseReportFailureReason;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use App\Reporting\Domain\ValueObject\ExpenseReportRateChoice;
use App\Reporting\Domain\ValueObject\ExpenseReportSettings;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use DateTimeImmutable;

final class ExpenseReport
{
    /** @var array<string, ExpenseReportRateChoice> */
    private array $rateChoices;

    /**
     * @param array<string, ExpenseReportRateChoice> $rateChoices
     */
    private function __construct(
        private readonly ExpenseReportId $id,
        private readonly FamilyId $familyId,
        private readonly UserId $createdByUserId,
        private ExpenseReportSettings $settings,
        private ExpenseReportStatus $status,
        private int $revision,
        private readonly DateTimeImmutable $createdAt,
        private DateTimeImmutable $updatedAt,
        array $rateChoices,
        private ?DateTimeImmutable $generationStartedAt,
        private ?DateTimeImmutable $completedAt,
        private ?ExpenseReportCalculationResult $result,
        private ?ExpenseReportFailureReason $failureReason,
    ) {
        $this->rateChoices = $rateChoices;
        $this->assertValidState();
    }

    public static function create(
        FamilyId $familyId,
        UserId $createdByUserId,
        ExpenseReportSettings $settings,
        DateTimeImmutable $now,
        ?ExpenseReportId $id = null,
    ): self {
        return new self(
            $id ?? ExpenseReportId::generate(),
            $familyId,
            $createdByUserId,
            $settings,
            ExpenseReportStatus::DRAFT,
            1,
            $now,
            $now,
            [],
            null,
            null,
            null,
            null,
        );
    }

    /**
     * @param list<ExpenseReportRateChoice> $rateChoices
     */
    public static function reconstitute(
        ExpenseReportId $id,
        FamilyId $familyId,
        UserId $createdByUserId,
        ExpenseReportSettings $settings,
        ExpenseReportStatus $status,
        int $revision,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
        array $rateChoices,
        ?DateTimeImmutable $generationStartedAt,
        ?DateTimeImmutable $completedAt,
        ?ExpenseReportCalculationResult $result,
        ?ExpenseReportFailureReason $failureReason,
    ): self {
        $choicesByKey = [];
        foreach ($rateChoices as $choice) {
            if (!$choice->targetCurrency->equals($settings->reportingCurrency) || isset($choicesByKey[$choice->key()])) {
                throw new InvalidExpenseReportException(ExpenseReportError::INVALID_RATE_CHOICE);
            }
            $choicesByKey[$choice->key()] = $choice;
        }

        return new self(
            $id,
            $familyId,
            $createdByUserId,
            $settings,
            $status,
            $revision,
            $createdAt,
            $updatedAt,
            $choicesByKey,
            $generationStartedAt,
            $completedAt,
            $result,
            $failureReason,
        );
    }

    public function updateSettings(ExpenseReportSettings $settings, DateTimeImmutable $now): void
    {
        $this->assertDraft();
        if ($this->settings->equals($settings)) {
            return;
        }

        if (!$this->settings->reportingCurrency->equals($settings->reportingCurrency)) {
            $this->rateChoices = array_filter(
                $this->rateChoices,
                static fn(ExpenseReportRateChoice $choice): bool => $choice->targetCurrency->equals(
                    $settings->reportingCurrency,
                ),
            );
        }
        $this->settings = $settings;
        $this->recordChange($now);
    }

    public function chooseRate(ExpenseReportRateChoice $choice, DateTimeImmutable $now): void
    {
        $this->assertDraft();
        if (!$choice->targetCurrency->equals($this->settings->reportingCurrency)) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_RATE_CHOICE);
        }

        $existing = $this->rateChoices[$choice->key()] ?? null;
        if ($existing?->equals($choice)) {
            return;
        }

        $this->rateChoices[$choice->key()] = $choice;
        $this->recordChange($now);
    }

    public function startGeneration(DateTimeImmutable $now): ExpenseReportGenerationSnapshot
    {
        $this->assertDraft();
        $this->status = ExpenseReportStatus::GENERATING;
        $this->generationStartedAt = $now;
        $this->recordChange($now);

        return new ExpenseReportGenerationSnapshot(
            $this->id,
            $this->familyId,
            $this->createdByUserId,
            $this->revision,
            $this->settings,
            $this->getRateChoices(),
        );
    }

    public function markGenerated(ExpenseReportCalculationResult $result, DateTimeImmutable $now): void
    {
        if ($this->status !== ExpenseReportStatus::GENERATING) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_STATE_TRANSITION);
        }
        if (!$this->settings->calculationSettings()->equals($result->settings)) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_RESULT);
        }

        $this->result = $result;
        $this->failureReason = null;
        $this->completedAt = $now;
        $this->status = ExpenseReportStatus::GENERATED;
        $this->recordChange($now);
    }

    public function markFailed(ExpenseReportFailureReason $reason, DateTimeImmutable $now): void
    {
        if ($this->status !== ExpenseReportStatus::GENERATING) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_STATE_TRANSITION);
        }

        $this->result = null;
        $this->failureReason = $reason;
        $this->completedAt = $now;
        $this->status = ExpenseReportStatus::FAILED;
        $this->recordChange($now);
    }

    public function returnToDraft(DateTimeImmutable $now): void
    {
        if ($this->status !== ExpenseReportStatus::GENERATING) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_STATE_TRANSITION);
        }

        $this->generationStartedAt = null;
        $this->completedAt = null;
        $this->result = null;
        $this->failureReason = null;
        $this->status = ExpenseReportStatus::DRAFT;
        $this->recordChange($now);
    }

    public function retryGeneration(DateTimeImmutable $now): ExpenseReportGenerationSnapshot
    {
        if ($this->status !== ExpenseReportStatus::FAILED) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_STATE_TRANSITION);
        }

        $this->generationStartedAt = $now;
        $this->completedAt = null;
        $this->result = null;
        $this->failureReason = null;
        $this->status = ExpenseReportStatus::GENERATING;
        $this->recordChange($now);

        return new ExpenseReportGenerationSnapshot(
            $this->id,
            $this->familyId,
            $this->createdByUserId,
            $this->revision,
            $this->settings,
            $this->getRateChoices(),
        );
    }

    public function generationSnapshot(): ExpenseReportGenerationSnapshot
    {
        if ($this->status !== ExpenseReportStatus::GENERATING || $this->generationStartedAt === null) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_STATE_TRANSITION);
        }

        return new ExpenseReportGenerationSnapshot(
            $this->id,
            $this->familyId,
            $this->createdByUserId,
            $this->revision,
            $this->settings,
            $this->getRateChoices(),
        );
    }

    public function getId(): ExpenseReportId
    {
        return $this->id;
    }

    public function getFamilyId(): FamilyId
    {
        return $this->familyId;
    }

    public function getCreatedByUserId(): UserId
    {
        return $this->createdByUserId;
    }

    public function getSettings(): ExpenseReportSettings
    {
        return $this->settings;
    }

    public function getStatus(): ExpenseReportStatus
    {
        return $this->status;
    }

    public function getRevision(): int
    {
        return $this->revision;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /** @return list<ExpenseReportRateChoice> */
    public function getRateChoices(): array
    {
        return array_values($this->rateChoices);
    }

    public function getRateChoice(string $key): ?ExpenseReportRateChoice
    {
        return $this->rateChoices[$key] ?? null;
    }

    public function getGenerationStartedAt(): ?DateTimeImmutable
    {
        return $this->generationStartedAt;
    }

    public function getCompletedAt(): ?DateTimeImmutable
    {
        return $this->completedAt;
    }

    public function getResult(): ?ExpenseReportCalculationResult
    {
        return $this->result;
    }

    public function getFailureReason(): ?ExpenseReportFailureReason
    {
        return $this->failureReason;
    }

    private function assertDraft(): void
    {
        if ($this->status !== ExpenseReportStatus::DRAFT) {
            throw new InvalidExpenseReportException(ExpenseReportError::REPORT_NOT_EDITABLE);
        }
    }

    private function recordChange(DateTimeImmutable $now): void
    {
        ++$this->revision;
        $this->updatedAt = $now;
    }

    private function assertValidState(): void
    {
        if ($this->revision < 1) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_STATE_TRANSITION);
        }

        $valid = match ($this->status) {
            ExpenseReportStatus::DRAFT => $this->generationStartedAt === null
                && $this->completedAt === null
                && $this->result === null
                && $this->failureReason === null,
            ExpenseReportStatus::GENERATING => $this->generationStartedAt !== null
                && $this->completedAt === null
                && $this->result === null
                && $this->failureReason === null,
            ExpenseReportStatus::GENERATED => $this->generationStartedAt !== null
                && $this->completedAt !== null
                && $this->result !== null
                && $this->failureReason === null
                && $this->settings->calculationSettings()->equals($this->result->settings),
            ExpenseReportStatus::FAILED => $this->generationStartedAt !== null
                && $this->completedAt !== null
                && $this->result === null
                && $this->failureReason !== null,
        };

        if (
            !$valid
            || ($this->completedAt !== null && $this->completedAt < $this->generationStartedAt)
        ) {
            throw new InvalidExpenseReportException(ExpenseReportError::INVALID_STATE_TRANSITION);
        }
    }
}
