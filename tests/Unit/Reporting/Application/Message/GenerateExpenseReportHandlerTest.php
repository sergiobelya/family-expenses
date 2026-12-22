<?php

namespace App\Tests\Unit\Reporting\Application\Message;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Message\ExpenseReportProcessingOutcome;
use App\Reporting\Application\Message\GenerateExpenseReportHandler;
use App\Reporting\Application\Message\GenerateExpenseReportMessage;
use App\Reporting\Application\Message\ExpenseReportProcessingStatus;
use App\Reporting\Application\Service\ExpenseReportGenerationProcessorInterface;
use App\Reporting\Application\Settings\ExpenseReportFamilySettings;
use App\Reporting\Application\Settings\ExpenseReportFamilySettingsProviderInterface;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationResult;
use App\Reporting\Domain\Entity\ExpenseReport;
use App\Reporting\Domain\Repository\ExpenseReportRepositoryInterface;
use App\Reporting\Domain\ValueObject\ExpenseReportPeriod;
use App\Reporting\Domain\ValueObject\ExpenseReportSettings;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use App\Reporting\Domain\ValueObject\ReportRateBasis;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use App\Reporting\Domain\ValueObject\ExpenseReportRateType;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class GenerateExpenseReportHandlerTest extends TestCase
{
    private ExpenseReportRepositoryInterface&MockObject $reports;
    private ExpenseReportFamilySettingsProviderInterface&MockObject $familySettings;
    private ExpenseReportGenerationProcessorInterface&MockObject $processor;
    private ExpenseReport $report;
    private FamilyId $familyId;
    private UserId $userId;

    #[\Override]
    protected function setUp(): void
    {
        $this->reports = $this->createMock(ExpenseReportRepositoryInterface::class);
        $this->familySettings = $this->createMock(ExpenseReportFamilySettingsProviderInterface::class);
        $this->processor = $this->createMock(ExpenseReportGenerationProcessorInterface::class);
        $this->familyId = FamilyId::fromString(Uuid::v7()->toRfc4122());
        $this->userId = UserId::fromString(Uuid::v7()->toRfc4122());
        $this->report = ExpenseReport::create(
            $this->familyId,
            $this->userId,
            $this->settings('ECB'),
            new DateTimeImmutable('2026-12-14T12:00:00+00:00'),
        );
        $this->report->startGeneration(new DateTimeImmutable('2026-12-14T12:01:00+00:00'));
    }

    public function testPrepareGeneratesReportAndCommitRevalidatesCurrentFamilySettings(): void
    {
        $this->reports->expects(self::exactly(2))->method('find')->willReturn($this->report);
        $this->reports->expects(self::once())->method('save')->with($this->report, 2)->willReturn(true);
        $this->familySettings->expects(self::exactly(2))
            ->method('findForUser')
            ->willReturnOnConsecutiveCalls(
                new ExpenseReportFamilySettings(CurrencyCode::fromString('PLN'), Timezone::fromString('UTC'), 'ECB'),
                new ExpenseReportFamilySettings(CurrencyCode::fromString('PLN'), Timezone::fromString('UTC'), null),
            );
        $result = $this->reportCalculationResult();
        $this->processor->expects(self::once())
            ->method('generate')
            ->with($this->report->generationSnapshot())
            ->willReturn(new ExpenseReportProcessingOutcome(ExpenseReportProcessingStatus::GENERATED, $result));
        $handler = $this->handler();
        $message = $this->message();
        $prepared = $handler->prepare($message->toPayload(), $message->idempotencyKey());

        $outcome = $handler->commit($prepared, $message->idempotencyKey());

        self::assertSame(ExpenseReportProcessingStatus::SETTINGS_CHANGED->value, $outcome['status']);
        self::assertSame(ExpenseReportStatus::DRAFT, $this->report->getStatus());
        self::assertNull($this->report->getResult());
    }

    public function testPrepareDoesNotRunForStaleReportRevision(): void
    {
        $this->reports->expects(self::once())->method('find')->willReturn($this->report);
        $this->familySettings->expects(self::never())->method('findForUser');
        $this->processor->expects(self::never())->method('generate');
        $handler = $this->handler();
        $staleMessage = new GenerateExpenseReportMessage($this->report->getId(), $this->familyId, $this->userId, 1);

        $prepared = $handler->prepare($staleMessage->toPayload(), $staleMessage->idempotencyKey());

        self::assertSame(ExpenseReportProcessingStatus::SESSION_CHANGED->value, $prepared['outcome']['status']);
    }

    public function testCommitReturnsAccessRevokedWhenMembershipIsLostDuringGeneration(): void
    {
        $this->reports->expects(self::exactly(2))->method('find')->willReturn($this->report);
        $this->reports->expects(self::once())->method('save')->with($this->report, 2)->willReturn(true);
        $this->familySettings->expects(self::exactly(2))
            ->method('findForUser')
            ->willReturnOnConsecutiveCalls(
                new ExpenseReportFamilySettings(CurrencyCode::fromString('PLN'), Timezone::fromString('UTC'), 'ECB'),
                null,
            );
        $this->processor->expects(self::once())
            ->method('generate')
            ->willReturn(new ExpenseReportProcessingOutcome(
                ExpenseReportProcessingStatus::GENERATED,
                $this->reportCalculationResult(),
            ));
        $handler = $this->handler();
        $message = $this->message();
        $prepared = $handler->prepare($message->toPayload(), $message->idempotencyKey());

        $outcome = $handler->commit($prepared, $message->idempotencyKey());

        self::assertSame(ExpenseReportProcessingStatus::ACCESS_REVOKED->value, $outcome['status']);
    }

    private function handler(): GenerateExpenseReportHandler
    {
        return new GenerateExpenseReportHandler(
            $this->reports,
            $this->familySettings,
            $this->processor,
            new MockClock('2026-12-14T00:02:00+00:00'),
        );
    }

    private function message(): GenerateExpenseReportMessage
    {
        return new GenerateExpenseReportMessage(
            $this->report->getId(),
            $this->familyId,
            $this->userId,
            $this->report->getRevision(),
        );
    }

    private function reportCalculationResult(): ExpenseReportCalculationResult
    {
        $currency = CurrencyCode::fromString('PLN');

        return new ExpenseReportCalculationResult(
            $this->report->getSettings()->calculationSettings(),
            MoneyAmount::fromMinorUnitsAllowZero('0', $currency),
            0,
            0,
            [],
            [],
        );
    }

    private function settings(?string $provider): ExpenseReportSettings
    {
        return new ExpenseReportSettings(
            new ExpenseReportPeriod('2026-12-01', '2026-12-31'),
            CurrencyCode::fromString('PLN'),
            Timezone::fromString('UTC'),
            $provider,
            ReportTimeGrouping::ENTIRE_PERIOD,
            false,
            false,
        );
    }
}
