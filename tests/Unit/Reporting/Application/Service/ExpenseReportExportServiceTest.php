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
use App\Reporting\Application\Api\ExpenseReportExportServiceInterface;
use App\Reporting\Application\Api\ExpenseReportServiceInterface;
use App\Reporting\Application\Export\ExpenseReportExportFormat;
use App\Reporting\Application\Message\ExportExpenseReportMessage;
use App\Reporting\Application\Result\ExpenseReportAggregate;
use App\Reporting\Application\Result\ExpenseReportView;
use App\Reporting\Application\Service\ExpenseReportExportService;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class ExpenseReportExportServiceTest extends TestCase
{
    #[DataProvider('formats')]
    public function testRequestQueuesFormatSpecificReportingMessage(ExpenseReportExportFormat $format): void
    {
        $familyId = FamilyId::fromString(Uuid::v7()->toRfc4122());
        $userId = UserId::fromString(Uuid::v7()->toRfc4122());
        $reportId = ExpenseReportId::fromString(Uuid::v7()->toRfc4122());
        $currency = CurrencyCode::fromString('PLN');
        $requestId = str_repeat('c', 32);
        $aggregate = new ExpenseReportAggregate(
            '2026-03-01',
            '2026-03-31',
            $currency,
            ReportTimeGrouping::DAY,
            false,
            false,
            MoneyAmount::fromMinorUnitsAllowZero('5000', $currency),
            1,
            0,
            [],
            [],
        );
        $report = new ExpenseReportView(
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
        $message = new ExportExpenseReportMessage($format, $reportId, $familyId, $userId, 3, $requestId);
        $reports = $this->createMock(ExpenseReportServiceInterface::class);
        $reports->expects(self::once())
            ->method('find')
            ->with((string) $reportId, $familyId, $userId)
            ->willReturn($report);
        $queue = $this->createMock(AsyncCommandQueueInterface::class);
        $queue->expects(self::once())
            ->method('enqueueReporting')
            ->with(
                self::callback(static fn(ExportExpenseReportMessage $queued): bool
                    => $queued->toPayload() === $message->toPayload()),
                $message->idempotencyKey(),
            )
            ->willReturn(new CommandExecution(
                CommandExecutionId::fromString(Uuid::v7()->toRfc4122()),
                $message->idempotencyKey(),
                $format->commandType(),
                $message->toPayload(),
                CommandExecutionStatus::PENDING,
                null,
                new DateTimeImmutable('2026-03-31T12:00:00+00:00'),
                null,
                null,
            ));

        $this->service($reports, $queue)->request($format, (string) $reportId, $familyId, $userId, 3, $requestId);
    }

    /** @return iterable<string, array{ExpenseReportExportFormat}> */
    public static function formats(): iterable
    {
        foreach (ExpenseReportExportFormat::cases() as $format) {
            yield $format->value => [$format];
        }
    }

    private function service(
        ExpenseReportServiceInterface $reports,
        AsyncCommandQueueInterface $queue,
    ): ExpenseReportExportServiceInterface {
        return new ExpenseReportExportService($reports, $queue);
    }
}
