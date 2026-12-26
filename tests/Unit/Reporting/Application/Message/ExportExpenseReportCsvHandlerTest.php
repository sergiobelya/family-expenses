<?php

namespace App\Tests\Unit\Reporting\Application\Message;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Message\ExportExpenseReportCsvHandler;
use App\Reporting\Application\Message\ExportExpenseReportCsvMessage;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationRateDetail;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationResult;
use App\Reporting\Domain\Entity\ExpenseReport;
use App\Reporting\Domain\Repository\ExpenseReportRepositoryInterface;
use App\Reporting\Domain\ValueObject\ExpenseReportPeriod;
use App\Reporting\Domain\ValueObject\ExpenseReportRateType;
use App\Reporting\Domain\ValueObject\ExpenseReportSettings;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use App\Reporting\Domain\ValueObject\ReportRateBasis;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class ExportExpenseReportCsvHandlerTest extends TestCase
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
            [new ExpenseReportCalculationRateDetail(
                CurrencyCode::fromString('EUR'),
                $currency,
                ExchangeRateValue::fromString('4.2500'),
                new DateTimeImmutable('2026-03-01T00:00:00+00:00'),
                'ECB',
                null,
                false,
                ReportRateBasis::AUTOMATIC_HISTORICAL,
                ExpenseReportRateType::AUTOMATIC,
            )],
        ), new DateTimeImmutable('2026-03-31T12:02:00+00:00'));
    }

    public function testPrepareAndCommitProduceACompactReadyOutcomeWithoutChangingReport(): void
    {
        $this->reports->expects(self::exactly(2))->method('find')->willReturn($this->report);
        $message = $this->message();
        $handler = new ExportExpenseReportCsvHandler($this->reports);

        $prepared = $handler->prepare($message->toPayload(), $message->idempotencyKey());
        $outcome = $handler->commit($prepared, $message->idempotencyKey());

        self::assertSame('ready', $outcome['status']);
        self::assertSame(['status' => 'ready'], $outcome);
        self::assertSame(ExpenseReportStatus::GENERATED, $this->report->getStatus());
        self::assertSame(3, $this->report->getRevision());
    }

    public function testStaleReportDoesNotGenerateOrCommitCsv(): void
    {
        $this->reports->expects(self::exactly(2))
            ->method('find')
            ->willReturn(null);
        $message = $this->message();
        $handler = new ExportExpenseReportCsvHandler($this->reports);

        $prepared = $handler->prepare($message->toPayload(), $message->idempotencyKey());
        $outcome = $handler->commit($prepared, $message->idempotencyKey());

        self::assertSame(['status' => 'report_changed'], $outcome);
    }

    private function message(): ExportExpenseReportCsvMessage
    {
        return new ExportExpenseReportCsvMessage(
            $this->report->getId(),
            $this->report->getFamilyId(),
            $this->report->getCreatedByUserId(),
            $this->report->getRevision(),
            str_repeat('a', 32),
        );
    }
}
