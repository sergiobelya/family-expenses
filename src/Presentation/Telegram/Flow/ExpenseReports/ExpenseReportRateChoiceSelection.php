<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Reporting\Application\Projection\ExpenseReportRateRequirement;
use App\Reporting\Application\Session\ExpenseReportRateChoice;
use App\Reporting\Application\Session\ExpenseReportSession;
use App\Reporting\Application\Session\ExpenseReportSessionService;
use Throwable;

final readonly class ExpenseReportRateChoiceSelection
{
    public function __construct(
        private ExpenseReportRateRequirementsFinder $requirementsFinder,
        private ExpenseReportSessionService $sessions,
    ) {}

    public function setAutomatic(ExpenseReportSession $session, ?string $currency): ?ExpenseReportSession
    {
        $requirement = $this->requirement($session, $currency);
        if ($requirement === null) {
            return null;
        }

        return $this->sessions->setRateChoice(
            $session->id,
            $session->familyId,
            $session->requestedByUserId,
            $session->privateChatId,
            $session->revision,
            ExpenseReportRateChoice::automatic($requirement->sourceCurrency, $session->reportingCurrency),
        );
    }

    /** @param list<string> $unavailableCurrencies */
    public function unconverted(
        ExpenseReportSession $session,
        ?string $currency,
        array $unavailableCurrencies,
    ): ?ExpenseReportSession {
        $requirement = $this->requirement($session, $currency);
        if ($requirement === null || !in_array((string) $requirement->sourceCurrency, $unavailableCurrencies, true)) {
            return null;
        }

        return $this->sessions->setRateChoice(
            $session->id,
            $session->familyId,
            $session->requestedByUserId,
            $session->privateChatId,
            $session->revision,
            ExpenseReportRateChoice::unconverted($requirement->sourceCurrency, $session->reportingCurrency),
        );
    }

    public function setAutomaticForAll(ExpenseReportSession $session): ExpenseReportSession
    {
        $choices = array_map(
            static fn(ExpenseReportRateRequirement $requirement): ExpenseReportRateChoice => ExpenseReportRateChoice::automatic(
                $requirement->sourceCurrency,
                $session->reportingCurrency,
            ),
            $this->requirementsFinder->find($session)->requirements,
        );

        return $this->sessions->setRateChoices(
            $session->id,
            $session->familyId,
            $session->requestedByUserId,
            $session->privateChatId,
            $session->revision,
            $choices,
        );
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
