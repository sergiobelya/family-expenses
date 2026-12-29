<?php

namespace App\Tests\Unit\Reporting\Application\Service;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Application\Transaction\TransactionRunnerInterface;
use App\Reporting\Application\Result\ExpenseReportAggregateMapper;
use App\Reporting\Application\Result\ExpenseReportViewMapper;
use App\Reporting\Application\Service\ExpenseReportService;
use App\Reporting\Application\Service\ExpenseReportCreationService;
use App\Reporting\Application\Settings\ExpenseReportFamilySettings;
use App\Reporting\Application\Settings\ExpenseReportFamilySettingsProviderInterface;
use App\Reporting\Domain\Entity\ExpenseReport;
use App\Reporting\Domain\Repository\ExpenseReportRepositoryInterface;
use App\Reporting\Domain\ValueObject\ExpenseReportPeriod;
use App\Reporting\Domain\ValueObject\ExpenseReportRateChoice;
use App\Reporting\Domain\ValueObject\ExpenseReportSettings;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(ExpenseReportService::class)]
final class ExpenseReportServiceTest extends TestCase
{
    public function testNoOpSettingsAndRateChoicesKeepTheRevisionStable(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $now = new DateTimeImmutable('2026-12-20T12:00:00+00:00');
        $report = ExpenseReport::create($familyId, $userId, $this->settings(), $now);
        $choice = ExpenseReportRateChoice::manual(
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('PLN'),
            ExchangeRateValue::fromString('4.2500'),
        );
        $report->chooseRate($choice, $now);

        $repository = $this->createMock(ExpenseReportRepositoryInterface::class);
        $repository->method('find')->willReturn($report);
        $repository->expects(self::never())->method('save');
        $familySettings = $this->createMock(ExpenseReportFamilySettingsProviderInterface::class);
        $familySettings->method('findForUser')->willReturn(new ExpenseReportFamilySettings(
            CurrencyCode::fromString('PLN'),
            Timezone::fromString('UTC'),
            'ECB',
        ));
        $service = new ExpenseReportService(
            $repository,
            $familySettings,
            new ExpenseReportViewMapper(new ExpenseReportAggregateMapper()),
            new MockClock('2026-12-20T12:01:00+00:00'),
            new ExpenseReportCreationService(
                $repository,
                $familySettings,
                new ExpenseReportViewMapper(new ExpenseReportAggregateMapper()),
                new MockClock('2026-12-20T12:01:00+00:00'),
                $this->createMock(CommandExecutionStoreInterface::class),
                $this->createMock(TransactionRunnerInterface::class),
            ),
        );

        $settingsView = $service->updateSettings(
            (string) $report->getId(),
            $familyId,
            $userId,
            $report->getRevision(),
            new DateTimeImmutable('2026-12-01', new \DateTimeZone('UTC')),
            new DateTimeImmutable('2026-12-31', new \DateTimeZone('UTC')),
            ReportTimeGrouping::DAY,
            false,
            false,
        );
        $choiceView = $service->setRateChoice(
            (string) $report->getId(),
            $familyId,
            $userId,
            $report->getRevision(),
            $choice,
        );

        self::assertSame($report->getRevision(), $settingsView->revision);
        self::assertSame($report->getRevision(), $choiceView->revision);
        self::assertSame([$choice], $choiceView->rateChoices);
    }

    private function settings(): ExpenseReportSettings
    {
        return new ExpenseReportSettings(
            new ExpenseReportPeriod('2026-12-01', '2026-12-31'),
            CurrencyCode::fromString('PLN'),
            Timezone::fromString('UTC'),
            'ECB',
            ReportTimeGrouping::DAY,
            false,
            false,
        );
    }
}
