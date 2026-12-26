<?php

namespace App\Tests\Unit\Reporting\Application\Service;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\Message\AsyncCommandQueueInterface;
use App\Core\Domain\ValueObject\CommandExecutionId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Api\ExpenseReportServiceInterface;
use App\Reporting\Application\Exception\ExpenseReportConflictException;
use App\Reporting\Application\Message\ExportExpenseReportCsvMessage;
use App\Reporting\Application\Result\ExpenseReportAggregate;
use App\Reporting\Application\Result\ExpenseReportView;
use App\Reporting\Application\Service\ExpenseReportCsvExportService;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class ExpenseReportCsvExportServiceTest extends TestCase
{
    private ExpenseReportServiceInterface&MockObject $reports;
    private AsyncCommandQueueInterface&MockObject $queue;
    private ExpenseReportView $report;

    #[\Override]
    protected function setUp(): void
    {
        $familyId = FamilyId::fromString(Uuid::v7()->toRfc4122());
        $userId = UserId::fromString(Uuid::v7()->toRfc4122());
        $currency = CurrencyCode::fromString('PLN');
        $reportId = ExpenseReportId::fromString(Uuid::v7()->toRfc4122());
        $aggregate = new ExpenseReportAggregate(
            '2026-03-01',
            '2026-03-31',
            $currency,
            ReportTimeGrouping::DAY,
            false,
            false,
            MoneyAmount::fromDecimal('50.00', $currency),
            1,
            0,
            [],
            [],
        );
        $this->report = new ExpenseReportView(
            $reportId,
            $familyId,
            $userId,
            $currency,
            new DateTimeImmutable('2026-03-01T00:00:00+00:00'),
            new DateTimeImmutable('2026-03-31T00:00:00+00:00'),
            ReportTimeGrouping::DAY,
            false,
            false,
            3,
            [],
            ExpenseReportStatus::GENERATED,
            $aggregate,
            null,
        );
        $this->reports = $this->createMock(ExpenseReportServiceInterface::class);
        $this->queue = $this->createMock(AsyncCommandQueueInterface::class);
    }

    public function testRequestQueuesReportingMessageWithStableRequestKey(): void
    {
        $requestId = str_repeat('c', 32);
        $message = new ExportExpenseReportCsvMessage(
            $this->report->id,
            $this->report->familyId,
            $this->report->createdByUserId,
            $this->report->revision,
            $requestId,
        );
        $this->reports->expects(self::once())
            ->method('find')
            ->with((string) $this->report->id, $this->report->familyId, $this->report->createdByUserId)
            ->willReturn($this->report);
        $this->queue->expects(self::once())
            ->method('enqueueReporting')
            ->with(self::callback(static fn(ExportExpenseReportCsvMessage $queued): bool
                => $queued->toPayload() === $message->toPayload()), $message->idempotencyKey())
            ->willReturn(new CommandExecution(
                CommandExecutionId::fromString(Uuid::v7()->toRfc4122()),
                $message->idempotencyKey(),
                ExportExpenseReportCsvMessage::TYPE,
                $message->toPayload(),
                CommandExecutionStatus::PENDING,
                null,
                new DateTimeImmutable('2026-03-31T12:00:00+00:00'),
                null,
                null,
            ));

        $this->service()->request(
            (string) $this->report->id,
            $this->report->familyId,
            $this->report->createdByUserId,
            $this->report->revision,
            $requestId,
        );
    }

    public function testRequestRejectsNonGeneratedReportWithoutQueueing(): void
    {
        $this->reports->method('find')->willReturn(new ExpenseReportView(
            $this->report->id,
            $this->report->familyId,
            $this->report->createdByUserId,
            $this->report->reportingCurrency,
            $this->report->periodStart,
            $this->report->periodEnd,
            $this->report->timeGrouping,
            $this->report->groupByStore,
            $this->report->groupByCategory,
            $this->report->revision,
            [],
            ExpenseReportStatus::DRAFT,
            null,
            null,
        ));
        $this->queue->expects(self::never())->method('enqueueReporting');

        $this->expectException(ExpenseReportConflictException::class);
        $this->service()->request(
            (string) $this->report->id,
            $this->report->familyId,
            $this->report->createdByUserId,
            $this->report->revision,
            str_repeat('d', 32),
        );
    }

    private function service(): ExpenseReportCsvExportService
    {
        return new ExpenseReportCsvExportService($this->reports, $this->queue);
    }
}
