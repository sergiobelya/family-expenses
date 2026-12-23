<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Result\ExpenseReportAggregate;
use App\Reporting\Domain\ValueObject\ExpenseReportRateChoice;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;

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
        public ?ExpenseReportAggregate $result,
        public bool $timeGroupingExplicit,
        public string $familyName,
        public string $language,
        public ?ExpenseReportGenerationStage $generationStage,
        public ?int $progressMessageId,
        public array $unavailableCurrencies,
        public ExpenseReportStatus $status = ExpenseReportStatus::DRAFT,
        public ?int $generationRevision = null,
    ) {}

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
}
