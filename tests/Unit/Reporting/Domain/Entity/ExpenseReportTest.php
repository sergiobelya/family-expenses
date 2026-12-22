<?php

namespace App\Tests\Unit\Reporting\Domain\Entity;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationResult;
use App\Reporting\Domain\Entity\ExpenseReport;
use App\Reporting\Domain\Exception\ExpenseReportError;
use App\Reporting\Domain\Exception\InvalidExpenseReportException;
use App\Reporting\Domain\ValueObject\ExpenseReportFailureReason;
use App\Reporting\Domain\ValueObject\ExpenseReportPeriod;
use App\Reporting\Domain\ValueObject\ExpenseReportRateChoice;
use App\Reporting\Domain\ValueObject\ExpenseReportSettings;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(ExpenseReport::class)]
final class ExpenseReportTest extends TestCase
{
    public function testDraftStoresSettingsAndPreservesManualChoiceWhenProviderChanges(): void
    {
        $now = new DateTimeImmutable('2026-12-20T12:00:00+00:00');
        $report = ExpenseReport::create($this->familyId(), $this->userId(), $this->settings(), $now);
        $manualChoice = ExpenseReportRateChoice::manual(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('PLN'),
            ExchangeRateValue::fromString('4.2500'),
        );

        $report->chooseRate($manualChoice, $now);
        $report->updateSettings($this->settings(provider: 'NBP'), $now->modify('+1 minute'));

        self::assertSame(ExpenseReportStatus::DRAFT, $report->getStatus());
        self::assertSame(3, $report->getRevision());
        self::assertSame([$manualChoice], $report->getRateChoices());
        self::assertSame('NBP', $report->getSettings()->rateProviderId);
    }

    public function testChangingReportingCurrencyDropsChoicesForPreviousTarget(): void
    {
        $now = new DateTimeImmutable('2026-12-20T12:00:00+00:00');
        $report = ExpenseReport::create($this->familyId(), $this->userId(), $this->settings(), $now);
        $report->chooseRate(
            ExpenseReportRateChoice::manual(
                CurrencyCode::fromString('EUR'),
                CurrencyCode::fromString('PLN'),
                ExchangeRateValue::fromString('4.2500'),
            ),
            $now,
        );

        $report->updateSettings($this->settings(CurrencyCode::fromString('USD')), $now->modify('+1 minute'));

        self::assertSame([], $report->getRateChoices());
        self::assertSame('USD', (string) $report->getSettings()->reportingCurrency);
    }

    public function testStartingGenerationFreezesReportAndReturnsTelegramNeutralSnapshot(): void
    {
        $now = new DateTimeImmutable('2026-12-20T12:00:00+00:00');
        $report = ExpenseReport::create($this->familyId(), $this->userId(), $this->settings(), $now);
        $report->chooseRate(
            ExpenseReportRateChoice::automatic(
                CurrencyCode::fromString('EUR'),
                CurrencyCode::fromString('PLN'),
            ),
            $now,
        );

        $snapshot = $report->startGeneration($now->modify('+1 minute'));

        self::assertSame($report->getId(), $snapshot->reportId);
        self::assertSame($report->getFamilyId(), $snapshot->familyId);
        self::assertSame($report->getCreatedByUserId(), $snapshot->requestedByUserId);
        self::assertSame(3, $snapshot->revision);
        self::assertCount(1, $snapshot->rateChoices);
        self::assertSame(ExpenseReportStatus::GENERATING, $report->getStatus());
        $this->expectException(InvalidExpenseReportException::class);
        $report->updateSettings($this->settings(provider: 'NBU'), $now->modify('+2 minutes'));
    }

    public function testGenerationCanBeCompletedAndFailureIsTerminal(): void
    {
        $now = new DateTimeImmutable('2026-12-20T12:00:00+00:00');
        $report = ExpenseReport::create($this->familyId(), $this->userId(), $this->settings(), $now);
        $report->startGeneration($now->modify('+1 minute'));
        $result = new ExpenseReportCalculationResult(
            $this->settings()->calculationSettings(),
            MoneyAmount::fromMinorUnitsAllowZero('0', CurrencyCode::fromString('PLN')),
            0,
            0,
            [],
            [],
        );

        $report->markGenerated($result, $now->modify('+2 minutes'));

        self::assertSame(ExpenseReportStatus::GENERATED, $report->getStatus());
        self::assertSame($result, $report->getResult());
        self::assertNull($report->getFailureReason());

        $failed = ExpenseReport::create($this->familyId(), $this->userId(), $this->settings(), $now);
        $failed->startGeneration($now->modify('+1 minute'));
        $failed->markFailed(ExpenseReportFailureReason::PROCESSING_FAILED, $now->modify('+2 minutes'));

        self::assertSame(ExpenseReportStatus::FAILED, $failed->getStatus());
        self::assertSame(ExpenseReportFailureReason::PROCESSING_FAILED, $failed->getFailureReason());
        try {
            $failed->startGeneration($now->modify('+3 minutes'));
            self::fail('A failed report cannot be generated again.');
        } catch (InvalidExpenseReportException $exception) {
            self::assertSame(ExpenseReportError::REPORT_NOT_EDITABLE, $exception->reason);
        }
    }

    private function settings(
        ?CurrencyCode $currency = null,
        ?string $provider = 'ECB',
    ): ExpenseReportSettings {
        return new ExpenseReportSettings(
            new ExpenseReportPeriod('2026-12-01', '2026-12-31'),
            $currency ?? CurrencyCode::fromString('PLN'),
            Timezone::fromString('Europe/Warsaw'),
            $provider,
            ReportTimeGrouping::MONTH,
            false,
            false,
        );
    }

    private function familyId(): FamilyId
    {
        return FamilyId::fromString(Uuid::v7()->toRfc4122());
    }

    private function userId(): UserId
    {
        return UserId::fromString(Uuid::v7()->toRfc4122());
    }
}
