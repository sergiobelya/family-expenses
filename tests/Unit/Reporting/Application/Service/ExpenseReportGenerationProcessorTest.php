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
use App\Reporting\Application\Service\ExpenseReportCategoryAllocator;
use App\Reporting\Application\Service\ExpenseReportGenerationProcessor;
use App\Reporting\Application\Service\ExpenseReportGenerationProgressPublisherInterface;
use App\Reporting\Application\Service\ExpenseReportTimeBucketFactory;
use App\Reporting\Application\Session\ExpenseReportGenerationStatus;
use App\Reporting\Application\Session\ExpenseReportRateChoice;
use App\Reporting\Application\Session\ExpenseReportSession;
use App\Reporting\Domain\ValueObject\ReportRateBasis;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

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
        $aggregator = new ExpenseReportAggregator(
            new ExpenseReportCategoryAllocator(),
            new ExpenseReportTimeBucketFactory(),
        );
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

        $outcome = $this->processor->generate($this->session(), 'ECB', $this->timezone);

        self::assertSame(ExpenseReportGenerationStatus::GENERATED, $outcome->status);
        self::assertNotNull($outcome->aggregate);
        self::assertSame('4936', $outcome->aggregate->convertedSubtotal->getMinorUnits());
        self::assertSame(ReportRateBasis::SAVED, $outcome->aggregate->rateDetails[0]->basis);
    }

    public function testManualRateSurvivesSettingAndProviderChangesAndOverridesAutomaticRates(): void
    {
        $expense = $this->expense();
        $this->readRepository->method('findExpenses')->willReturn([$expense]);
        $this->rateResolver->expects(self::never())->method('resolve');

        $session = $this->session([
            ExpenseReportRateChoice::manual($this->eur, $this->pln, ExchangeRateValue::fromString('4')),
        ])->withSettings(
            new DateTimeImmutable('2026-01-01', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-12-31', new DateTimeZone('UTC')),
            ReportTimeGrouping::MONTH,
            false,
            false,
            false,
            new DateTimeImmutable('2026-12-13T12:00:00+00:00'),
        );
        $outcome = $this->processor->generate($session, 'NBP', $this->timezone);

        self::assertSame(ExpenseReportGenerationStatus::GENERATED, $outcome->status);
        self::assertNotNull($outcome->aggregate);
        self::assertSame('4936', $outcome->aggregate->convertedSubtotal->getMinorUnits());
        self::assertSame(ReportRateBasis::MANUAL_OVERRIDE, $outcome->aggregate->rateDetails[0]->basis);
        self::assertNull($outcome->aggregate->rateDetails[0]->rateDate);
        self::assertSame('manual', $outcome->aggregate->rateDetails[0]->rateType);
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

        $outcome = $this->processor->generate($this->session(), 'ECB', $this->timezone);

        self::assertSame(ExpenseReportGenerationStatus::GENERATED, $outcome->status);
        self::assertNotNull($outcome->aggregate);
        self::assertSame('4936', $outcome->aggregate->convertedSubtotal->getMinorUnits());
        self::assertSame(ReportRateBasis::CURRENT_RATE_FALLBACK, $outcome->aggregate->rateDetails[0]->basis);
        self::assertSame('2026-12-13', $outcome->aggregate->rateDetails[0]->rateDate?->format('Y-m-d'));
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
            ->willReturnCallback(static function (ExpenseReportSession $session) use (&$events): void {
                self::assertSame('report:progress', $session->generationKey);
                $events[] = 'generation_started';
            });

        $this->processor->generate($this->session()->withGeneration('report:progress', 0), 'ECB', $this->timezone);

        self::assertSame(['rate_resolved', 'generation_started'], $events);
    }

    public function testReturnsUnavailableCurrenciesWhenHistoricalAndCurrentRatesAreMissing(): void
    {
        $this->readRepository->method('findExpenses')->willReturn([$this->expense('2026-12-10')]);
        $this->rateResolver->expects(self::exactly(2))
            ->method('resolve')
            ->willReturnCallback(static fn(CurrencyCode $source, CurrencyCode $target, DateTimeImmutable $date): ?ExchangeRateResolutionView
                => null);

        $outcome = $this->processor->generate($this->session(), 'ECB', $this->timezone);

        self::assertSame(ExpenseReportGenerationStatus::RATE_UNAVAILABLE, $outcome->status);
        self::assertNull($outcome->aggregate);
        self::assertSame([$this->eur], $outcome->unavailableCurrencies);
    }

    public function testExplicitUnconvertedChoiceProducesAnIncompleteReportWithoutRateLookup(): void
    {
        $this->readRepository->method('findExpenses')->willReturn([$this->expense()]);
        $this->rateResolver->expects(self::never())->method('resolve');

        $outcome = $this->processor->generate(
            $this->session([ExpenseReportRateChoice::unconverted($this->eur, $this->pln)]),
            'ECB',
            $this->timezone,
        );

        self::assertSame(ExpenseReportGenerationStatus::GENERATED, $outcome->status);
        self::assertNotNull($outcome->aggregate);
        self::assertSame(1, $outcome->aggregate->unconvertedExpenseCount);
        self::assertSame('0', $outcome->aggregate->convertedSubtotal->getMinorUnits());
    }

    public function testTechnicalRateFailureIsNotConvertedToUnavailableOutcome(): void
    {
        $this->readRepository->method('findExpenses')->willReturn([$this->expense()]);
        $this->rateResolver->expects(self::once())->method('resolve')->willThrowException(new \RuntimeException('provider unavailable'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('provider unavailable');

        $this->processor->generate($this->session(), 'ECB', $this->timezone);
    }

    /** @param list<ExpenseReportRateChoice> $rateChoices */
    private function session(array $rateChoices = []): ExpenseReportSession
    {
        return new ExpenseReportSession(
            Uuid::v7()->toRfc4122(),
            FamilyId::fromString(Uuid::v7()->toRfc4122()),
            UserId::fromString(Uuid::v7()->toRfc4122()),
            123456,
            $this->pln,
            new DateTimeImmutable('2026-12-01', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-12-31', new DateTimeZone('UTC')),
            ReportTimeGrouping::ENTIRE_PERIOD,
            false,
            false,
            0,
            $rateChoices,
            null,
            0,
            null,
            new DateTimeImmutable('2026-12-14', new DateTimeZone('UTC')),
        );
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
