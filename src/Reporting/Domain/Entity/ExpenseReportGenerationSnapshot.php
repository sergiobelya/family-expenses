<?php

namespace App\Reporting\Domain\Entity;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use App\Reporting\Domain\ValueObject\ExpenseReportRateChoice;
use App\Reporting\Domain\ValueObject\ExpenseReportSettings;

final readonly class ExpenseReportGenerationSnapshot
{
    /**
     * @param list<ExpenseReportRateChoice> $rateChoices
     */
    public function __construct(
        public ExpenseReportId $reportId,
        public FamilyId $familyId,
        public UserId $requestedByUserId,
        public int $revision,
        public ExpenseReportSettings $settings,
        public array $rateChoices,
    ) {}

    public function choiceFor(CurrencyCode $sourceCurrency): ?ExpenseReportRateChoice
    {
        $key = (string) $sourceCurrency . ':' . (string) $this->settings->reportingCurrency;
        foreach ($this->rateChoices as $choice) {
            if ($choice->key() === $key) {
                return $choice;
            }
        }

        return null;
    }
}
