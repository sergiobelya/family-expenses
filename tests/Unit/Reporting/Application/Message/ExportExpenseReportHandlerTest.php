<?php

namespace App\Tests\Unit\Reporting\Application\Message;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Export\ExpenseReportExportFormat;
use App\Reporting\Application\Message\ExportExpenseReportHandler;
use App\Reporting\Application\Message\ExportExpenseReportMessage;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationResult;
use App\Reporting\Domain\Entity\ExpenseReport;
use App\Reporting\Domain\Repository\ExpenseReportRepositoryInterface;
use App\Reporting\Domain\ValueObject\ExpenseReportPeriod;
use App\Reporting\Domain\ValueObject\ExpenseReportSettings;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class ExportExpenseReportHandlerTest extends TestCase
{
    private ExpenseReportRepositoryInterface&MockObject $reports;
    private ExpenseReport $report;

    #[\Override]
    protected function setUp(): void
    {
        $familyId = FamilyId::fromString(Uuid::v7()->toRfc4122());
        $userId = UserId::fromString(Uuid::v7()->toRfc4122());
        $currency = CurrencyCode::fromString('PLN');
        $this->reports = $this->createMock(ExpenseReportRepositoryInterface::class);
        $this->report = ExpenseReport::create(
            $familyId,
            $userId,
            new ExpenseReportSettings(
                new ExpenseReportPeriod('2026-03-01', '2026-03-31'),
                $currency,
                Timezone::fromString('UTC'),
                null,
                ReportTimeGrouping::DAY,
                false,
                false,
            ),
            new DateTimeImmutable('2026-03-31T12:00:00+00:00'),
        );
        $this->report->startGeneration(new DateTimeImmutable('2026-03-31T12:01:00+00:00'));
        $this->report->markGenerated(new ExpenseReportCalculationResult(
            $this->report->getSettings()->calculationSettings(),
            MoneyAmount::fromMinorUnitsAllowZero('5000', $currency),
            1,
            0,
            [],
            [],
        ), new DateTimeImmutable('2026-03-31T12:02:00+00:00'));
    }

    public function testSupportsAndCommitsBothExportFormats(): void
    {
        $handler = new ExportExpenseReportHandler($this->reports);
        $formats = ExpenseReportExportFormat::cases();
        foreach ($formats as $format) {
            self::assertTrue($handler->supports($format->commandType()));
        }
        self::assertFalse($handler->supports('reports.export.pdf'));

        $this->reports->expects(self::exactly(count($formats) * 2))->method('find')->willReturn($this->report);
        foreach ($formats as $index => $format) {
            $message = $this->message($format, str_repeat(dechex($index + 10), 32));
            $prepared = $handler->prepare($message->toPayload(), $message->idempotencyKey());

            self::assertSame(['status' => 'ready'], $handler->commit($prepared, $message->idempotencyKey()));
        }
        self::assertSame(ExpenseReportStatus::GENERATED, $this->report->getStatus());
    }

    public function testLegacyCsvPayloadWithoutFormatIsAccepted(): void
    {
        $message = $this->message(ExpenseReportExportFormat::CSV);
        $payload = $message->toPayload();
        unset($payload['format']);
        $this->reports->expects(self::exactly(2))->method('find')->willReturn($this->report);
        $handler = new ExportExpenseReportHandler($this->reports);

        $prepared = $handler->prepare($payload, $message->idempotencyKey());

        self::assertSame(['status' => 'ready'], $handler->commit($prepared, $message->idempotencyKey()));
    }

    public function testMismatchedPayloadFormatIsRejected(): void
    {
        $message = $this->message(ExpenseReportExportFormat::XLSX);
        $payload = $message->toPayload();
        $payload['format'] = ExpenseReportExportFormat::CSV->value;
        $this->reports->expects(self::never())->method('find');
        $handler = new ExportExpenseReportHandler($this->reports);

        $this->expectException(\InvalidArgumentException::class);
        $handler->prepare($payload, $message->idempotencyKey());
    }

    public function testExplicitNullFormatIsRejected(): void
    {
        $message = $this->message(ExpenseReportExportFormat::XLSX);
        $payload = $message->toPayload();
        $payload['format'] = null;
        $this->reports->expects(self::never())->method('find');
        $handler = new ExportExpenseReportHandler($this->reports);

        $this->expectException(\InvalidArgumentException::class);
        $handler->prepare($payload, $message->idempotencyKey());
    }

    private function message(
        ExpenseReportExportFormat $format,
        string $requestId = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    ): ExportExpenseReportMessage {
        return new ExportExpenseReportMessage(
            $format,
            $this->report->getId(),
            $this->report->getFamilyId(),
            $this->report->getCreatedByUserId(),
            $this->report->getRevision(),
            $requestId,
        );
    }
}
