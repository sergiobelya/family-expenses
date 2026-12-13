<?php

namespace App\Tests\Unit\Reporting\Application\Message;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Message\GenerateExpenseReportHandler;
use App\Reporting\Application\Message\GenerateExpenseReportMessage;
use App\Reporting\Application\Result\ExpenseReportAggregate;
use App\Reporting\Application\Service\ExpenseReportGenerationProcessorInterface;
use App\Reporting\Application\Session\ExpenseReportAggregateSerializer;
use App\Reporting\Application\Session\ExpenseReportGenerationOutcome;
use App\Reporting\Application\Session\ExpenseReportGenerationStatus;
use App\Reporting\Application\Session\ExpenseReportSession;
use App\Reporting\Application\Session\ExpenseReportSessionRepositoryInterface;
use App\Reporting\Application\Settings\ExpenseReportFamilySettings;
use App\Reporting\Application\Settings\ExpenseReportFamilySettingsProviderInterface;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class GenerateExpenseReportHandlerTest extends TestCase
{
    private ExpenseReportSessionRepositoryInterface&MockObject $sessions;
    private ExpenseReportFamilySettingsProviderInterface&MockObject $familySettings;
    private ExpenseReportGenerationProcessorInterface&MockObject $processor;
    private ExpenseReportAggregateSerializer $aggregateSerializer;
    private ExpenseReportSession $session;
    private FamilyId $familyId;
    private UserId $userId;

    #[\Override]
    protected function setUp(): void
    {
        $this->sessions = $this->createMock(ExpenseReportSessionRepositoryInterface::class);
        $this->familySettings = $this->createMock(ExpenseReportFamilySettingsProviderInterface::class);
        $this->processor = $this->createMock(ExpenseReportGenerationProcessorInterface::class);
        $this->aggregateSerializer = new ExpenseReportAggregateSerializer();
        $this->familyId = FamilyId::fromString(Uuid::v7()->toRfc4122());
        $this->userId = UserId::fromString(Uuid::v7()->toRfc4122());
        $this->session = new ExpenseReportSession(
            Uuid::v7()->toRfc4122(),
            $this->familyId,
            $this->userId,
            123456,
            CurrencyCode::fromString('PLN'),
            new DateTimeImmutable('2026-12-01', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-12-31', new DateTimeZone('UTC')),
            ReportTimeGrouping::ENTIRE_PERIOD,
            false,
            false,
            2,
            [],
            'report:current-attempt',
            0,
            null,
            new DateTimeImmutable('2026-12-14T12:00:00+00:00'),
        );
    }

    public function testPrepareGeneratesReportAndCommitRevalidatesCurrentFamilySettings(): void
    {
        $this->sessions->expects(self::exactly(2))->method('find')->willReturn($this->session);
        $this->familySettings->expects(self::exactly(2))
            ->method('findForUser')
            ->willReturnOnConsecutiveCalls(
                new ExpenseReportFamilySettings(CurrencyCode::fromString('PLN'), Timezone::fromString('UTC'), 'ECB'),
                new ExpenseReportFamilySettings(CurrencyCode::fromString('PLN'), Timezone::fromString('UTC'), null),
            );
        $this->processor->expects(self::once())
            ->method('generate')
            ->with($this->session, 'ECB', Timezone::fromString('UTC'))
            ->willReturn(new ExpenseReportGenerationOutcome(ExpenseReportGenerationStatus::GENERATED, $this->aggregate()));
        $handler = $this->handler();
        $message = $this->message();
        $prepared = $handler->prepare($message->toPayload(), 'report:current-attempt');

        $outcome = $handler->commit($prepared, 'report:current-attempt');

        self::assertSame(ExpenseReportGenerationStatus::SETTINGS_CHANGED->value, $outcome['status']);
        self::assertNull($outcome['aggregate']);
    }

    public function testPrepareDoesNotRunForStaleSessionRevision(): void
    {
        $this->sessions->expects(self::once())->method('find')->willReturn($this->session);
        $this->familySettings->expects(self::never())->method('findForUser');
        $this->processor->expects(self::never())->method('generate');
        $handler = $this->handler();
        $staleMessage = new GenerateExpenseReportMessage(
            $this->session->id,
            $this->familyId,
            $this->userId,
            $this->session->privateChatId,
            $this->session->revision - 1,
        );

        $prepared = $handler->prepare($staleMessage->toPayload(), 'report:previous-attempt');

        self::assertSame(ExpenseReportGenerationStatus::SESSION_CHANGED->value, $prepared['outcome']['status']);
    }

    public function testCommitReturnsAccessRevokedWhenMembershipIsLostDuringGeneration(): void
    {
        $this->sessions->expects(self::exactly(2))->method('find')->willReturn($this->session);
        $this->familySettings->expects(self::exactly(2))
            ->method('findForUser')
            ->willReturnOnConsecutiveCalls(
                new ExpenseReportFamilySettings(CurrencyCode::fromString('PLN'), Timezone::fromString('UTC'), 'ECB'),
                null,
            );
        $this->processor->expects(self::once())
            ->method('generate')
            ->willReturn(new ExpenseReportGenerationOutcome(ExpenseReportGenerationStatus::GENERATED, $this->aggregate()));
        $handler = $this->handler();
        $prepared = $handler->prepare($this->message()->toPayload(), 'report:current-attempt');

        $outcome = $handler->commit($prepared, 'report:current-attempt');

        self::assertSame(ExpenseReportGenerationStatus::ACCESS_REVOKED->value, $outcome['status']);
    }

    private function handler(): GenerateExpenseReportHandler
    {
        return new GenerateExpenseReportHandler(
            $this->sessions,
            $this->familySettings,
            $this->processor,
            $this->aggregateSerializer,
        );
    }

    private function message(): GenerateExpenseReportMessage
    {
        return new GenerateExpenseReportMessage(
            $this->session->id,
            $this->familyId,
            $this->userId,
            $this->session->privateChatId,
            $this->session->revision,
        );
    }

    private function aggregate(): ExpenseReportAggregate
    {
        $currency = CurrencyCode::fromString('PLN');

        return new ExpenseReportAggregate(
            '2026-12-01',
            '2026-12-31',
            $currency,
            ReportTimeGrouping::ENTIRE_PERIOD,
            false,
            false,
            MoneyAmount::fromMinorUnitsAllowZero('0', $currency),
            0,
            0,
            [],
            [],
        );
    }
}
