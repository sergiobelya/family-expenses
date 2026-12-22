<?php

namespace App\Tests\Unit\Reporting\Application\Service;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Application\Message\AsyncCommandQueueInterface;
use App\Core\Application\Transaction\TransactionRunnerInterface;
use App\Core\Domain\ValueObject\CommandExecutionId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Message\GenerateExpenseReportMessage;
use App\Reporting\Application\Result\ExpenseReportAggregateMapper;
use App\Reporting\Application\Result\ExpenseReportViewMapper;
use App\Reporting\Application\Service\ExpenseReportGenerationService;
use App\Reporting\Application\Settings\ExpenseReportFamilySettings;
use App\Reporting\Application\Settings\ExpenseReportFamilySettingsProviderInterface;
use App\Reporting\Domain\Entity\ExpenseReport;
use App\Reporting\Domain\Repository\ExpenseReportRepositoryInterface;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use App\Reporting\Domain\ValueObject\ExpenseReportFailureReason;
use App\Reporting\Domain\ValueObject\ExpenseReportPeriod;
use App\Reporting\Domain\ValueObject\ExpenseReportSettings;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(ExpenseReportGenerationService::class)]
final class ExpenseReportGenerationServiceTest extends TestCase
{
    public function testReportReservationIsSavedBeforeOutboxEnqueueWithinOneTransaction(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $report = ExpenseReport::create($familyId, $userId, $this->settings(), new DateTimeImmutable('2026-12-20'));
        $events = [];

        $reports = $this->createMock(ExpenseReportRepositoryInterface::class);
        $reports->expects(self::once())
            ->method('find')
            ->with($familyId, $userId, $report->getId())
            ->willReturn($report);
        $reports->expects(self::once())
            ->method('save')
            ->with($report, 1)
            ->willReturnCallback(static function () use (&$events): bool {
                $events[] = 'report_saved';

                return true;
            });
        $familySettings = $this->createMock(ExpenseReportFamilySettingsProviderInterface::class);
        $familySettings->method('findForUser')->willReturn(new ExpenseReportFamilySettings(
            CurrencyCode::fromString('PLN'),
            Timezone::fromString('UTC'),
            'ECB',
        ));
        $queue = $this->createMock(AsyncCommandQueueInterface::class);
        $queue->expects(self::once())
            ->method('enqueueReporting')
            ->willReturnCallback(static function (GenerateExpenseReportMessage $message, string $key) use (&$events): CommandExecution {
                self::assertSame($message->idempotencyKey(), $key);
                $events[] = 'outbox_enqueued';

                return new CommandExecution(
                    CommandExecutionId::generate(),
                    $key,
                    GenerateExpenseReportMessage::TYPE,
                    $message->toPayload(),
                    CommandExecutionStatus::PENDING,
                    null,
                    new DateTimeImmutable('2026-12-20'),
                    null,
                    null,
                );
            });
        $executions = $this->createMock(CommandExecutionStoreInterface::class);
        $executions->expects(self::once())->method('findByIdempotencyKey')->willReturn(null);
        $transactions = $this->createMock(TransactionRunnerInterface::class);
        $transactions->expects(self::once())
            ->method('run')
            ->willReturnCallback(static function (callable $operation) use (&$events): mixed {
                $events[] = 'transaction_started';
                $result = $operation();
                $events[] = 'transaction_committed';

                return $result;
            });
        $service = new ExpenseReportGenerationService(
            $reports,
            $familySettings,
            $queue,
            $executions,
            $transactions,
            new ExpenseReportViewMapper(new ExpenseReportAggregateMapper()),
            new MockClock('2026-12-20T12:00:00+00:00'),
        );

        $view = $service->generate($report->getId(), $familyId, $userId, 1);

        self::assertSame(['transaction_started', 'report_saved', 'outbox_enqueued', 'transaction_committed'], $events);
        self::assertSame('generating', $view->status->value);
        self::assertSame(2, $view->revision);
    }

    public function testRetryUsesNewGenerationRevisionAndStableCommandKey(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $report = ExpenseReport::create($familyId, $userId, $this->settings(), new DateTimeImmutable('2026-12-20'));
        $report->startGeneration(new DateTimeImmutable('2026-12-20T00:01:00+00:00'));
        $report->markFailed(\App\Reporting\Domain\ValueObject\ExpenseReportFailureReason::PROCESSING_FAILED, new DateTimeImmutable('2026-12-20T00:02:00+00:00'));

        $reports = $this->createMock(ExpenseReportRepositoryInterface::class);
        $reports->method('find')->willReturn($report);
        $reports->expects(self::once())->method('save')->with($report, 3)->willReturn(true);
        $familySettings = $this->createMock(ExpenseReportFamilySettingsProviderInterface::class);
        $familySettings->method('findForUser')->willReturn(new ExpenseReportFamilySettings(
            CurrencyCode::fromString('PLN'),
            Timezone::fromString('UTC'),
            'ECB',
        ));
        $executions = $this->createMock(CommandExecutionStoreInterface::class);
        $executions->expects(self::once())->method('findByIdempotencyKey')
            ->with('reports.generate:' . $report->getId() . ':4')
            ->willReturn(null);
        $queue = $this->createMock(AsyncCommandQueueInterface::class);
        $queue->expects(self::once())->method('enqueueReporting')
            ->with(
                self::callback(static fn(GenerateExpenseReportMessage $message): bool => $message->generationRevision === 4),
                'reports.generate:' . $report->getId() . ':4',
            )
            ->willReturn(new CommandExecution(
                CommandExecutionId::generate(),
                'reports.generate:' . $report->getId() . ':4',
                GenerateExpenseReportMessage::TYPE,
                [],
                CommandExecutionStatus::PENDING,
                null,
                new DateTimeImmutable('2026-12-20'),
                null,
                null,
            ));
        $transactions = $this->createMock(TransactionRunnerInterface::class);
        $transactions->method('run')->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $service = new ExpenseReportGenerationService(
            $reports,
            $familySettings,
            $queue,
            $executions,
            $transactions,
            new ExpenseReportViewMapper(new ExpenseReportAggregateMapper()),
            new MockClock('2026-12-20T12:00:00+00:00'),
        );

        $view = $service->generate($report->getId(), $familyId, $userId, 3, retry: true);

        self::assertEquals(ExpenseReportId::fromString((string) $report->getId()), $view->id);
        self::assertSame(4, $view->revision);
        self::assertSame('generating', $view->status->value);
    }

    public function testTerminalFailureReturnsReportToDraftWhenFamilySettingsChanged(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $report = ExpenseReport::create($familyId, $userId, $this->settings(), new DateTimeImmutable('2026-12-20'));
        $report->startGeneration(new DateTimeImmutable('2026-12-20T00:01:00+00:00'));

        $reports = $this->createMock(ExpenseReportRepositoryInterface::class);
        $reports->expects(self::once())->method('find')->willReturn($report);
        $reports->expects(self::once())->method('save')->with($report, 2)->willReturn(true);
        $familySettings = $this->createMock(ExpenseReportFamilySettingsProviderInterface::class);
        $familySettings->expects(self::once())->method('findForUser')->willReturn(new ExpenseReportFamilySettings(
            CurrencyCode::fromString('PLN'),
            Timezone::fromString('UTC'),
            'NBP',
        ));
        $service = new ExpenseReportGenerationService(
            $reports,
            $familySettings,
            $this->createMock(AsyncCommandQueueInterface::class),
            $this->createMock(CommandExecutionStoreInterface::class),
            $this->createMock(TransactionRunnerInterface::class),
            new ExpenseReportViewMapper(new ExpenseReportAggregateMapper()),
            new MockClock('2026-12-20T12:00:00+00:00'),
        );

        $view = $service->markFailedAfterRetries(
            $report->getId(),
            $familyId,
            $userId,
            2,
            ExpenseReportFailureReason::PROCESSING_FAILED,
        );

        self::assertNotNull($view);
        self::assertSame('draft', $view->status->value);
        self::assertSame('ECB', $report->getSettings()->rateProviderId);
        self::assertNull($view->failureReason);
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
