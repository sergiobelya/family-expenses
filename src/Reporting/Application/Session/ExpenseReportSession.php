<?php

namespace App\Reporting\Application\Session;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Result\ExpenseReportAggregate;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class ExpenseReportSession
{
    /**
     * @param list<ExpenseReportRateChoice> $rateChoices
     */
    public function __construct(
        public string $id,
        public FamilyId $familyId,
        public UserId $requestedByUserId,
        public int $privateChatId,
        public CurrencyCode $reportingCurrency,
        public DateTimeImmutable $periodStart,
        public DateTimeImmutable $periodEnd,
        public ReportTimeGrouping $timeGrouping,
        public bool $groupByStore,
        public bool $groupByCategory,
        public int $revision,
        public array $rateChoices,
        public ?string $generationKey,
        public int $generationAttempt,
        public ?ExpenseReportAggregate $result,
        public DateTimeImmutable $expiresAt,
        public bool $timeGroupingExplicit = false,
    ) {
        if (
            trim($id) === ''
            || $privateChatId <= 0
            || $revision < 0
            || $generationAttempt < 0
            || $periodStart->format('Y-m-d') > $periodEnd->format('Y-m-d')
            || ($generationKey !== null && trim($generationKey) === '')
        ) {
            throw new InvalidArgumentException('Invalid expense report session.');
        }

        $keys = [];
        foreach ($rateChoices as $choice) {
            if (!$choice->targetCurrency->equals($reportingCurrency)) {
                throw new InvalidArgumentException('Expense report session has an invalid rate choice.');
            }
            if (isset($keys[$choice->key()])) {
                throw new InvalidArgumentException('Expense report session has duplicate rate choices.');
            }
            $keys[$choice->key()] = true;
        }
        if ($result !== null && !$result->reportingCurrency->equals($reportingCurrency)) {
            throw new InvalidArgumentException('Expense report result uses a different reporting currency.');
        }
    }

    public function choiceFor(CurrencyCode $sourceCurrency): ?ExpenseReportRateChoice
    {
        $key = (string) $sourceCurrency . ':' . (string) $this->reportingCurrency;
        foreach ($this->rateChoices as $choice) {
            if ($choice->key() === $key) {
                return $choice;
            }
        }

        return null;
    }

    public function withSettings(
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd,
        ReportTimeGrouping $timeGrouping,
        bool $groupByStore,
        bool $groupByCategory,
        bool $timeGroupingExplicit,
        DateTimeImmutable $now,
    ): self {
        return new self(
            $this->id,
            $this->familyId,
            $this->requestedByUserId,
            $this->privateChatId,
            $this->reportingCurrency,
            self::dateOnly($periodStart),
            self::dateOnly($periodEnd),
            $timeGroupingExplicit ? $timeGrouping : self::defaultTimeGrouping($periodStart, $periodEnd),
            $groupByStore,
            $groupByCategory,
            $this->revision + 1,
            $this->rateChoices,
            null,
            0,
            null,
            $now->modify('+24 hours'),
            $timeGroupingExplicit,
        );
    }

    public function withRateChoice(ExpenseReportRateChoice $choice, DateTimeImmutable $now): self
    {
        return $this->withRateChoices([$choice], $now);
    }

    /**
     * @param list<ExpenseReportRateChoice> $rateChoices
     */
    public function withRateChoices(array $rateChoices, DateTimeImmutable $now): self
    {
        $choicesByKey = [];
        foreach ($this->rateChoices as $existing) {
            $choicesByKey[$existing->key()] = $existing;
        }
        foreach ($rateChoices as $choice) {
            if (!$choice->targetCurrency->equals($this->reportingCurrency)) {
                throw new InvalidArgumentException('Report rate choice must use the session reporting currency.');
            }
            $choicesByKey[$choice->key()] = $choice;
        }

        $choices = array_values($choicesByKey);

        return new self(
            $this->id,
            $this->familyId,
            $this->requestedByUserId,
            $this->privateChatId,
            $this->reportingCurrency,
            $this->periodStart,
            $this->periodEnd,
            $this->timeGrouping,
            $this->groupByStore,
            $this->groupByCategory,
            $this->revision + 1,
            $choices,
            null,
            0,
            null,
            $now->modify('+24 hours'),
            $this->timeGroupingExplicit,
        );
    }

    public function withGeneration(string $idempotencyKey, int $attempt): self
    {
        return new self(
            $this->id,
            $this->familyId,
            $this->requestedByUserId,
            $this->privateChatId,
            $this->reportingCurrency,
            $this->periodStart,
            $this->periodEnd,
            $this->timeGrouping,
            $this->groupByStore,
            $this->groupByCategory,
            $this->revision,
            $this->rateChoices,
            $idempotencyKey,
            $attempt,
            null,
            $this->expiresAt,
            $this->timeGroupingExplicit,
        );
    }

    public function withResult(ExpenseReportAggregate $result): self
    {
        return new self(
            $this->id,
            $this->familyId,
            $this->requestedByUserId,
            $this->privateChatId,
            $this->reportingCurrency,
            $this->periodStart,
            $this->periodEnd,
            $this->timeGrouping,
            $this->groupByStore,
            $this->groupByCategory,
            $this->revision,
            $this->rateChoices,
            $this->generationKey,
            $this->generationAttempt,
            $result,
            $this->expiresAt,
            $this->timeGroupingExplicit,
        );
    }

    private static function defaultTimeGrouping(DateTimeImmutable $periodStart, DateTimeImmutable $periodEnd): ReportTimeGrouping
    {
        $start = self::dateOnly($periodStart);
        $end = self::dateOnly($periodEnd);
        $nextMonth = $start->modify('first day of next month');
        $oneMonthBoundary = $nextMonth->setDate(
            (int) $nextMonth->format('Y'),
            (int) $nextMonth->format('n'),
            min((int) $start->format('j'), (int) $nextMonth->format('t')),
        );

        return $end <= $oneMonthBoundary
            ? ReportTimeGrouping::DAY
            : ReportTimeGrouping::MONTH;
    }

    private static function dateOnly(DateTimeImmutable $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date->format('Y-m-d'), new DateTimeZone('UTC'));
    }
}
