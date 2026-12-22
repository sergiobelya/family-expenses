<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Reporting\Application\Projection\ExpenseReportRateRequirement;
use App\Reporting\Application\Api\ExpenseReportServiceInterface;
use App\Reporting\Domain\ValueObject\ExpenseReportRateChoice;
use Throwable;

final readonly class ExpenseReportRateChoiceSelection
{
    public function __construct(
        private ExpenseReportRateRequirementsFinder $requirementsFinder,
        private ExpenseReportServiceInterface $reports,
        private ExpenseReportSessionPresenterInterface $presenter,
    ) {}

    public function setAutomatic(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ?string $currency,
    ): ?ExpenseReportSession {
        $requirement = $this->requirement($session, $currency);
        if ($requirement === null) {
            return null;
        }

        $report = $this->reports->setRateChoice(
            $session->id,
            $session->familyId,
            $session->requestedByUserId,
            $session->revision,
            ExpenseReportRateChoice::automatic($requirement->sourceCurrency, $session->reportingCurrency),
        );

        return $this->presenter->present($report, $context, $session->timeGroupingExplicit);
    }

    /** @param list<string> $unavailableCurrencies */
    public function unconverted(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ?string $currency,
        array $unavailableCurrencies,
    ): ?ExpenseReportSession {
        $requirement = $this->requirement($session, $currency);
        if ($requirement === null || !in_array((string) $requirement->sourceCurrency, $unavailableCurrencies, true)) {
            return null;
        }

        $report = $this->reports->setRateChoice(
            $session->id,
            $session->familyId,
            $session->requestedByUserId,
            $session->revision,
            ExpenseReportRateChoice::unconverted($requirement->sourceCurrency, $session->reportingCurrency),
        );

        return $this->presenter->present($report, $context, $session->timeGroupingExplicit);
    }

    public function setAutomaticForAll(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
    ): ExpenseReportSession {
        $choices = array_map(
            static fn(ExpenseReportRateRequirement $requirement): ExpenseReportRateChoice => ExpenseReportRateChoice::automatic(
                $requirement->sourceCurrency,
                $session->reportingCurrency,
            ),
            $this->requirementsFinder->find($session)->requirements,
        );

        $report = $this->reports->setRateChoices(
            $session->id,
            $session->familyId,
            $session->requestedByUserId,
            $session->revision,
            $choices,
        );

        return $this->presenter->present($report, $context, $session->timeGroupingExplicit);
    }

    public function requirement(ExpenseReportSession $session, ?string $currency): ?ExpenseReportRateRequirement
    {
        if ($currency === null) {
            return null;
        }
        try {
            $sourceCurrency = CurrencyCode::fromString($currency);
        } catch (Throwable) {
            return null;
        }

        foreach ($this->requirementsFinder->find($session)->requirements as $requirement) {
            if ($requirement->sourceCurrency->equals($sourceCurrency)) {
                return $requirement;
            }
        }

        return null;
    }
}
