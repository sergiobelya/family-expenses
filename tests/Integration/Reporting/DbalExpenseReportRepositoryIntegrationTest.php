<?php

declare(strict_types=1);

namespace App\Tests\Integration\Reporting;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationRateDetail;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationResult;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationRow;
use App\Reporting\Domain\Entity\ExpenseReport;
use App\Reporting\Domain\Repository\ExpenseReportRepositoryInterface;
use App\Reporting\Domain\ValueObject\ExpenseReportPeriod;
use App\Reporting\Domain\ValueObject\ExpenseReportRateChoice;
use App\Reporting\Domain\ValueObject\ExpenseReportRateType;
use App\Reporting\Domain\ValueObject\ExpenseReportSettings;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use App\Reporting\Domain\ValueObject\ReportRateBasis;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use App\Reporting\Application\Message\ExpenseReportProcessingOutcome;
use App\Reporting\Application\Message\ExpenseReportProcessingStatus;
use App\Reporting\Application\Message\GenerateExpenseReportHandler;
use App\Reporting\Application\Message\GenerateExpenseReportMessage;
use App\Reporting\Application\Service\ExpenseReportGenerationProcessorInterface;
use App\Reporting\Application\Settings\ExpenseReportFamilySettings;
use App\Reporting\Application\Settings\ExpenseReportFamilySettingsProviderInterface;
use App\Reporting\Infrastructure\Persistence\Doctrine\Repository\DbalExpenseReportRepository;
use App\Reporting\Infrastructure\Persistence\Doctrine\Repository\ExpenseReportDbalChildRepository;
use App\Reporting\Infrastructure\Persistence\Doctrine\Repository\ExpenseReportDbalMapper;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class DbalExpenseReportRepositoryIntegrationTest extends PostgreSqlIntegrationTestCase
{
    private ExpenseReportRepositoryInterface $reports;

    private FamilyId $familyId;

    private UserId $userId;

    private DateTimeImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        if (!$entityManager instanceof EntityManagerInterface) {
            throw new RuntimeException('The configured manager is not a Doctrine ORM entity manager.');
        }

        $this->familyId = FamilyId::generate();
        $this->userId = UserId::generate();
        $entityManager->persist(Family::create(
            name: 'Reports integration family',
            timezone: Timezone::fromString('Europe/Warsaw'),
            defaultExpenseCurrency: CurrencyCode::fromString('PLN'),
            reportingCurrency: CurrencyCode::fromString('PLN'),
            id: $this->familyId,
        ));
        $entityManager->persist(User::create(1, id: $this->userId));
        $entityManager->flush();

        $connection = $entityManager->getConnection();
        $children = new ExpenseReportDbalChildRepository($connection);
        $this->reports = new DbalExpenseReportRepository(
            $connection,
            $children,
            new ExpenseReportDbalMapper($children),
        );
        $this->now = new DateTimeImmutable('2026-12-20T12:00:00.123456+00:00');
    }

    public function testRoundTripScopesReportByFamilyAndOwnerAndPreservesRateChoices(): void
    {
        $report = ExpenseReport::create($this->familyId, $this->userId, $this->settings(), $this->now);
        $this->reports->create($report);
        $report->chooseRate(
            ExpenseReportRateChoice::manual(
                CurrencyCode::fromString('EUR'),
                CurrencyCode::fromString('PLN'),
                ExchangeRateValue::fromString('4.123456789'),
            ),
            $this->now->modify('+1 second'),
        );
        self::assertTrue($this->reports->save($report, 1));

        $loaded = $this->reports->find($this->familyId, $this->userId, $report->getId());

        self::assertNotNull($loaded);
        self::assertEquals($report->getId(), $loaded->getId());
        self::assertSame(2, $loaded->getRevision());
        self::assertSame('4.123456789', (string) $loaded->getRateChoices()[0]->manualRate);
        self::assertNull($this->reports->find(FamilyId::generate(), $this->userId, $report->getId()));
        self::assertNull($this->reports->find($this->familyId, UserId::generate(), $report->getId()));
    }

    public function testOptimisticRevisionAllowsOnlyOneConcurrentDraftUpdate(): void
    {
        $report = ExpenseReport::create($this->familyId, $this->userId, $this->settings(), $this->now);
        $this->reports->create($report);
        $first = $this->reports->find($this->familyId, $this->userId, $report->getId());
        $second = $this->reports->find($this->familyId, $this->userId, $report->getId());
        self::assertNotNull($first);
        self::assertNotNull($second);

        $first->updateSettings($this->settings(groupByStore: true), $this->now->modify('+1 second'));
        $second->updateSettings($this->settings(groupByCategory: true), $this->now->modify('+2 seconds'));

        self::assertTrue($this->reports->save($first, 1));
        self::assertFalse($this->reports->save($second, 1));
        $persisted = $this->reports->find($this->familyId, $this->userId, $report->getId());
        self::assertNotNull($persisted);
        self::assertTrue($persisted->getSettings()->groupByStore);
        self::assertFalse($persisted->getSettings()->groupByCategory);
    }

    public function testStaleReportGenerationCannotOverwriteAConcurrentCompletion(): void
    {
        $report = ExpenseReport::create($this->familyId, $this->userId, $this->settings(), $this->now);
        $this->reports->create($report);
        $generation = $report->startGeneration($this->now->modify('+1 second'));
        self::assertTrue($this->reports->save($report, 1));

        $message = new GenerateExpenseReportMessage(
            $report->getId(),
            $this->familyId,
            $this->userId,
            $report->getRevision(),
        );
        $familySettings = $this->createMock(ExpenseReportFamilySettingsProviderInterface::class);
        $familySettings->method('findForUser')->willReturn(new ExpenseReportFamilySettings(
            $report->getSettings()->reportingCurrency,
            $report->getSettings()->timezone,
            $report->getSettings()->rateProviderId,
        ));
        $processor = $this->createMock(ExpenseReportGenerationProcessorInterface::class);
        $processor->expects(self::once())
            ->method('generate')
            ->with($generation)
            ->willReturn(new ExpenseReportProcessingOutcome(
                ExpenseReportProcessingStatus::GENERATED,
                $this->buildResult($report->getSettings()),
            ));
        $handler = new GenerateExpenseReportHandler(
            $this->reports,
            $familySettings,
            $processor,
            new MockClock('2026-12-20T12:05:00+00:00'),
        );
        $prepared = $handler->prepare($message->toPayload(), $message->idempotencyKey());

        $concurrent = $this->reports->find($this->familyId, $this->userId, $report->getId());
        self::assertNotNull($concurrent);
        $concurrent->markGenerated($this->buildResult($concurrent->getSettings()), $this->now->modify('+2 seconds'));
        self::assertTrue($this->reports->save($concurrent, $report->getRevision()));

        $outcome = $handler->commit($prepared, $message->idempotencyKey());
        $persisted = $this->reports->find($this->familyId, $this->userId, $report->getId());

        self::assertSame(ExpenseReportProcessingStatus::SESSION_CHANGED->value, $outcome['status']);
        self::assertNotNull($persisted);
        self::assertSame(ExpenseReportStatus::GENERATED, $persisted->getStatus());
        self::assertSame(3, $persisted->getRevision());
        self::assertNotNull($persisted->getResult());
        self::assertSame('5132', $persisted->getResult()->convertedSubtotal->getMinorUnits());
    }

    public function testGeneratedResultAndChildrenAreSavedAtomicallyAndRoundTrip(): void
    {
        $report = ExpenseReport::create($this->familyId, $this->userId, $this->settings(), $this->now);
        $this->reports->create($report);
        $report->startGeneration($this->now->modify('+1 second'));
        self::assertTrue($this->reports->save($report, 1));
        $report->markGenerated($this->buildResult($report->getSettings()), $this->now->modify('+2 seconds'));

        self::assertTrue($this->reports->save($report, 2));
        $loaded = $this->reports->find($this->familyId, $this->userId, $report->getId());

        self::assertNotNull($loaded);
        self::assertSame(ExpenseReportStatus::GENERATED, $loaded->getStatus());
        $result = $loaded->getResult();
        self::assertNotNull($result);
        self::assertSame('5132', $result->convertedSubtotal->getMinorUnits());
        self::assertSame('PLN', (string) $result->rows[0]->amount->getCurrency());
        self::assertSame('1.234567890123', (string) $result->rateDetails[0]->rateUsed);
        self::assertSame('123456', $loaded->getCompletedAt()?->format('u'));
    }

    public function testDeletingReportAndFamilyCascadesAllResultChildren(): void
    {
        $report = $this->generatedReport();
        $connection = $this->database()->connection();
        self::assertTrue($this->reports->delete($this->familyId, $this->userId, $report->getId()));
        self::assertFalse($this->reports->delete($this->familyId, $this->userId, $report->getId()));

        self::assertSame(0, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM expense_report_rows WHERE report_id = :id',
            ['id' => (string) $report->getId()],
        ));
        self::assertSame(0, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM expense_report_rate_details WHERE report_id = :id',
            ['id' => (string) $report->getId()],
        ));

        $familyReport = $this->generatedReport();
        $connection->executeStatement('DELETE FROM families WHERE id = :id', ['id' => (string) $this->familyId]);

        self::assertSame(0, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM expense_reports WHERE id = :id',
            ['id' => (string) $familyReport->getId()],
        ));
        self::assertSame(0, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM expense_report_rate_choices WHERE report_id = :id',
            ['id' => (string) $familyReport->getId()],
        ));
    }

    private function generatedReport(): ExpenseReport
    {
        $report = ExpenseReport::create($this->familyId, $this->userId, $this->settings(), $this->now);
        $this->reports->create($report);
        $report->startGeneration($this->now->modify('+1 second'));
        self::assertTrue($this->reports->save($report, 1));
        $report->markGenerated($this->buildResult($report->getSettings()), $this->now->modify('+2 seconds'));
        self::assertTrue($this->reports->save($report, 2));

        return $report;
    }

    private function buildResult(ExpenseReportSettings $settings): ExpenseReportCalculationResult
    {
        $pln = $settings->reportingCurrency;
        return new ExpenseReportCalculationResult(
            $settings->calculationSettings(),
            MoneyAmount::fromMinorUnitsAllowZero('5132', $pln),
            2,
            1,
            [new ExpenseReportCalculationRow(
                '2026-12-01',
                '2026-12-31',
                null,
                null,
                CategoryId::fromString(Uuid::v7()->toRfc4122()),
                'Historical category name',
                MoneyAmount::fromMinorUnitsAllowZero('5132', $pln),
                1,
            )],
            [new ExpenseReportCalculationRateDetail(
                CurrencyCode::fromString('EUR'),
                $pln,
                ExchangeRateValue::fromString('1.234567890123'),
                null,
                null,
                null,
                false,
                ReportRateBasis::MANUAL_OVERRIDE,
                ExpenseReportRateType::MANUAL,
            )],
        );
    }

    private function settings(
        bool $groupByStore = false,
        bool $groupByCategory = false,
    ): ExpenseReportSettings {
        return new ExpenseReportSettings(
            new ExpenseReportPeriod('2026-12-01', '2026-12-31'),
            CurrencyCode::fromString('PLN'),
            Timezone::fromString('Europe/Warsaw'),
            'ECB',
            ReportTimeGrouping::MONTH,
            $groupByStore,
            $groupByCategory,
        );
    }
}
