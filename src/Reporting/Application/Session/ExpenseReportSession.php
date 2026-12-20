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
     * @param list<string> $unavailableCurrencies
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
        public string $familyName = '',
        public string $language = 'en',
        public ?ExpenseReportGenerationStage $generationStage = null,
        public ?int $progressMessageId = null,
        public array $unavailableCurrencies = [],
    ) {
        if (
            trim($id) === ''
            || $privateChatId <= 0
            || $revision < 0
            || $generationAttempt < 0
            || $periodStart->format('Y-m-d') > $periodEnd->format('Y-m-d')
            || ($generationKey !== null && trim($generationKey) === '')
            || trim($language) === ''
            || ($generationStage !== null && $generationKey === null)
            || ($progressMessageId !== null && $progressMessageId <= 0)
        ) {
            throw new InvalidArgumentException('Invalid expense report session.');
        }
        foreach ($unavailableCurrencies as $currency) {
            if (trim($currency) === '') {
                throw new InvalidArgumentException('Invalid unavailable report currency.');
            }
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
            $this->familyName,
            $this->language,
            null,
            $this->progressMessageId,
            [],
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

        return clone($this, [
            'revision' => $this->revision + 1,
            'rateChoices' => $choices,
            'generationKey' => null,
            'generationAttempt' => 0,
            'result' => null,
            'expiresAt' => $now->modify('+24 hours'),
            'generationStage' => null,
        ]);
    }

    public function withGeneration(string $idempotencyKey, int $attempt): self
    {
        return clone($this, [
            'generationKey' => $idempotencyKey,
            'generationAttempt' => $attempt,
            'result' => null,
            'generationStage' => ExpenseReportGenerationStage::CHECKING_RATES,
            'unavailableCurrencies' => [],
        ]);
    }

    public function withResult(ExpenseReportAggregate $result): self
    {
        return clone($this, [
            'result' => $result,
            'generationStage' => null,
            'unavailableCurrencies' => [],
        ]);
    }

    public function withGenerationStage(ExpenseReportGenerationStage $stage): self
    {
        return clone($this, ['generationStage' => $stage]);
    }

    public function withProgressMessageId(int $messageId): self
    {
        return clone($this, ['progressMessageId' => $messageId]);
    }

    /** @param list<string> $currencies */
    public function withUnavailableCurrencies(array $currencies): self
    {
        return clone($this, ['unavailableCurrencies' => $currencies]);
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
