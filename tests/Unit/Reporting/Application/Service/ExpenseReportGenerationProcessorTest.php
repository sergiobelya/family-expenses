<?php

namespace App\Tests\Unit\Reporting\Application\Service;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Currency\Application\Api\ExchangeRateResolutionView;
use App\Currency\Application\Api\ExchangeRateResolverInterface;
use App\Currency\Application\Api\ExchangeRateReadModel;
use App\Currency\Domain\Entity\ExchangeRate;
use App\Reporting\Application\Projection\ExpenseReportAppliedConversion;
use App\Reporting\Application\Projection\ExpenseReportReadExpense;
use App\Reporting\Application\Query\ExpenseReportReadRepositoryInterface;
use App\Reporting\Application\Service\ExpenseReportAggregator;
use App\Reporting\Application\Service\ExpenseReportGenerationProcessor;
use App\Reporting\Application\Service\ExpenseReportGenerationProgressPublisherInterface;
use App\Reporting\Application\Result\ExpenseReportAggregateMapper;
use App\Reporting\Application\Message\ExpenseReportProcessingStatus;
use App\Reporting\Domain\Service\ExpenseReportCalculator;
use App\Reporting\Domain\Service\ExpenseReportCategoryAllocator;
use App\Reporting\Domain\Service\ExpenseReportTimeBucketFactory;
use App\Reporting\Domain\ValueObject\ExpenseReportRateChoice;
use App\Reporting\Domain\ValueObject\ExpenseReportPeriod;
use App\Reporting\Domain\ValueObject\ExpenseReportSettings;
use App\Reporting\Domain\Entity\ExpenseReport;
use App\Reporting\Domain\Entity\ExpenseReportGenerationSnapshot;
use App\Reporting\Domain\ValueObject\ReportRateBasis;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class ExpenseReportGenerationProcessorTest extends TestCase
{
    private CurrencyCode $eur;
    private CurrencyCode $pln;
    private Timezone $timezone;
    private ExpenseReportReadRepositoryInterface&MockObject $readRepository;
    private ExchangeRateResolverInterface&MockObject $rateResolver;
    private ExpenseReportGenerationProgressPublisherInterface&MockObject $progressPublisher;
    private ExpenseReportGenerationProcessor $processor;

    #[\Override]
    protected function setUp(): void
    {
        $this->eur = CurrencyCode::fromString('EUR');
        $this->pln = CurrencyCode::fromString('PLN');
        $this->timezone = Timezone::fromString('UTC');
        $this->readRepository = $this->createMock(ExpenseReportReadRepositoryInterface::class);
        $this->rateResolver = $this->createMock(ExchangeRateResolverInterface::class);
        $this->progressPublisher = $this->createMock(ExpenseReportGenerationProgressPublisherInterface::class);
        $aggregator = new ExpenseReportAggregator(new ExpenseReportCalculator(
            new ExpenseReportCategoryAllocator(),
            new ExpenseReportTimeBucketFactory(),
        ), new ExpenseReportAggregateMapper());
        $this->processor = new ExpenseReportGenerationProcessor(
            $this->readRepository,
            $aggregator,
            $this->rateResolver,
            new MockClock('2026-12-13T12:00:00+00:00'),
            $this->progressPublisher,
        );
    }

    public function testUsesSavedConversionWithoutLookingUpRates(): void
    {
        $expense = $this->expense(
            appliedConversion: new ExpenseReportAppliedConversion(
                $this->eur,
                $this->pln,
                '4936',
                '4',
                new DateTimeImmutable('2026-12-10', new DateTimeZone('UTC')),
                'ECB',
                'ECB',
                false,
                ReportRateBasis::SAVED,
                'automatic',
            ),
        );
        $this->readRepository->expects(self::once())->method('findExpenses')->willReturn([$expense]);
        $this->rateResolver->expects(self::never())->method('resolve');

        $outcome = $this->processor->generate($this->snapshot());

        self::assertSame(ExpenseReportProcessingStatus::GENERATED, $outcome->status);
        self::assertNotNull($outcome->calculationResult);
        self::assertSame('4936', $outcome->calculationResult->convertedSubtotal->getMinorUnits());
        self::assertSame(ReportRateBasis::SAVED, $outcome->calculationResult->rateDetails[0]->basis);
    }

    public function testManualRateSurvivesSettingAndProviderChangesAndOverridesAutomaticRates(): void
    {
        $expense = $this->expense();
        $this->readRepository->method('findExpenses')->willReturn([$expense]);
        $this->rateResolver->expects(self::never())->method('resolve');

        $snapshot = $this->snapshot([
            ExpenseReportRateChoice::manual($this->eur, $this->pln, ExchangeRateValue::fromString('4')),
        ], 'NBP');
        $outcome = $this->processor->generate($snapshot);

        self::assertSame(ExpenseReportProcessingStatus::GENERATED, $outcome->status);
        self::assertNotNull($outcome->calculationResult);
        self::assertSame('4936', $outcome->calculationResult->convertedSubtotal->getMinorUnits());
        self::assertSame(ReportRateBasis::MANUAL_OVERRIDE, $outcome->calculationResult->rateDetails[0]->basis);
        self::assertNull($outcome->calculationResult->rateDetails[0]->rateDate);
        self::assertSame('manual', $outcome->calculationResult->rateDetails[0]->rateType->value);
    }

    public function testUsesHistoricalRateBeforeCurrentRateFallback(): void
    {
        $expense = $this->expense('2026-12-10');
        $this->readRepository->method('findExpenses')->willReturn([$expense]);
        $this->rateResolver->expects(self::exactly(2))
            ->method('resolve')
            ->willReturnCallback(function (...$arguments): ?ExchangeRateResolutionView {
                /** @var DateTimeImmutable $date */
                $date = $arguments[2];
                if ($date->format('Y-m-d') === '2026-12-10') {
                    return null;
                }

                return $this->rateFound($date, '4');
            });

        $outcome = $this->processor->generate($this->snapshot());

        self::assertSame(ExpenseReportProcessingStatus::GENERATED, $outcome->status);
        self::assertNotNull($outcome->calculationResult);
        self::assertSame('4936', $outcome->calculationResult->convertedSubtotal->getMinorUnits());
        self::assertSame(ReportRateBasis::CURRENT_RATE_FALLBACK, $outcome->calculationResult->rateDetails[0]->basis);
        self::assertSame('2026-12-13', $outcome->calculationResult->rateDetails[0]->rateDate?->format('Y-m-d'));
    }

    public function testPublishesGenerationProgressAfterRatesAreResolved(): void
    {
        $events = [];
        $this->readRepository->method('findExpenses')->willReturn([$this->expense()]);
        $this->rateResolver->expects(self::once())
            ->method('resolve')
            ->willReturnCallback(function () use (&$events): ExchangeRateResolutionView {
                $events[] = 'rate_resolved';

                return $this->rateFound(new DateTimeImmutable('2026-12-10T00:00:00+00:00'), '4');
            });
        $this->progressPublisher->expects(self::once())
            ->method('generationStarted')
            ->willReturnCallback(static function (\App\Reporting\Domain\Entity\ExpenseReportGenerationSnapshot $snapshot) use (&$events): void {
                self::assertSame(2, $snapshot->revision);
                $events[] = 'generation_started';
            });

        $this->processor->generate($this->snapshot());

        self::assertSame(['rate_resolved', 'generation_started'], $events);
    }

    public function testReturnsUnavailableCurrenciesWhenHistoricalAndCurrentRatesAreMissing(): void
    {
        $this->readRepository->method('findExpenses')->willReturn([$this->expense('2026-12-10')]);
        $this->rateResolver->expects(self::exactly(2))
            ->method('resolve')
            ->willReturnCallback(static fn(CurrencyCode $source, CurrencyCode $target, DateTimeImmutable $date): ?ExchangeRateResolutionView
                => null);

        $outcome = $this->processor->generate($this->snapshot());

        self::assertSame(ExpenseReportProcessingStatus::RATE_UNAVAILABLE, $outcome->status);
        self::assertNull($outcome->calculationResult);
        self::assertSame([$this->eur], $outcome->unavailableCurrencies);
    }

    public function testExplicitUnconvertedChoiceProducesAnIncompleteReportWithoutRateLookup(): void
    {
        $this->readRepository->method('findExpenses')->willReturn([$this->expense()]);
        $this->rateResolver->expects(self::never())->method('resolve');

        $outcome = $this->processor->generate(
            $this->snapshot([ExpenseReportRateChoice::unconverted($this->eur, $this->pln)]),
        );

        self::assertSame(ExpenseReportProcessingStatus::GENERATED, $outcome->status);
        self::assertNotNull($outcome->calculationResult);
        self::assertSame(1, $outcome->calculationResult->unconvertedExpenseCount);
        self::assertSame('0', $outcome->calculationResult->convertedSubtotal->getMinorUnits());
    }

    public function testTechnicalRateFailureIsNotConvertedToUnavailableOutcome(): void
    {
        $this->readRepository->method('findExpenses')->willReturn([$this->expense()]);
        $this->rateResolver->expects(self::once())->method('resolve')->willThrowException(new \RuntimeException('provider unavailable'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('provider unavailable');

        $this->processor->generate($this->snapshot());
    }

    /** @param list<ExpenseReportRateChoice> $rateChoices */
    private function snapshot(array $rateChoices = [], ?string $provider = 'ECB'): ExpenseReportGenerationSnapshot
    {
        $report = ExpenseReport::create(
            FamilyId::generate(),
            UserId::generate(),
            new ExpenseReportSettings(
                new ExpenseReportPeriod('2026-12-01', '2026-12-31'),
                $this->pln,
                $this->timezone,
                $provider,
                ReportTimeGrouping::ENTIRE_PERIOD,
                false,
                false,
            ),
            new DateTimeImmutable('2026-12-13T12:00:00+00:00'),
        );
        foreach ($rateChoices as $choice) {
            $report->chooseRate($choice, new DateTimeImmutable('2026-12-13T12:00:00+00:00'));
        }

        return $report->startGeneration(new DateTimeImmutable('2026-12-13T12:01:00+00:00'));
    }

    private function expense(
        string $purchaseDate = '2026-12-10',
        ?ExpenseReportAppliedConversion $appliedConversion = null,
    ): ExpenseReportReadExpense {
        return new ExpenseReportReadExpense(
            ExpenseId::generate(),
            $purchaseDate,
            StoreId::generate(),
            'Store',
            '1234',
            $this->eur,
            [],
            $appliedConversion,
        );
    }

    private function rateFound(DateTimeImmutable $date, string $value): ExchangeRateResolutionView
    {
        $rate = ExchangeRate::create(
            $this->eur,
            $this->pln,
            ExchangeRateValue::fromString($value),
            $date,
            $date,
            null,
            'ECB',
            'ECB',
            new DateTimeImmutable('2026-12-13T12:00:00+00:00'),
        );

        return new ExchangeRateResolutionView(ExchangeRateReadModel::fromExchangeRate($rate), false);
    }
}
