<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Domain\ValueObject\CommandExecutionId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportCallbackData;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportOutcomeDelivery;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportRateRequirementsFinder;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportResultPaginator;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportResultScreen;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportResultTextBuilder;
use App\Reporting\Application\Message\GenerateExpenseReportMessage;
use App\Reporting\Application\Result\ExpenseReportAggregate;
use App\Reporting\Application\Session\ExpenseReportAggregateSerializer;
use App\Reporting\Application\Session\ExpenseReportGenerationOutcome;
use App\Reporting\Application\Session\ExpenseReportGenerationStatus;
use App\Reporting\Application\Session\ExpenseReportSession;
use App\Reporting\Application\Session\ExpenseReportSessionRepositoryInterface;
use App\Reporting\Application\Session\ExpenseReportSessionService;
use App\Reporting\Application\Settings\ExpenseReportFamilySettings;
use App\Reporting\Application\Settings\ExpenseReportFamilySettingsProviderInterface;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ExpenseReportOutcomeDeliveryTest extends TestCase
{
    public function testStaleCompletedOutcomeIsMarkedDeliveredButReturnsFalse(): void
    {
        $familyId = FamilyId::fromString(Uuid::v7()->toRfc4122());
        $userId = UserId::fromString(Uuid::v7()->toRfc4122());
        $sessionId = Uuid::v7()->toRfc4122();
        $key = 'report:stale';
        $message = new GenerateExpenseReportMessage($sessionId, $familyId, $userId, 123456, 0);
        $execution = new CommandExecution(
            CommandExecutionId::generate(),
            $key,
            GenerateExpenseReportMessage::TYPE,
            $message->toPayload(),
            CommandExecutionStatus::SUCCEEDED,
            null,
            new DateTimeImmutable('2026-12-14T00:00:00+00:00'),
            new DateTimeImmutable('2026-12-14T00:01:00+00:00'),
            null,
        );
        $session = new ExpenseReportSession(
            $sessionId,
            $familyId,
            $userId,
            123456,
            CurrencyCode::fromString('PLN'),
            new DateTimeImmutable('2026-12-01T00:00:00+00:00'),
            new DateTimeImmutable('2026-12-31T00:00:00+00:00'),
            ReportTimeGrouping::DAY,
            false,
            false,
            1,
            [],
            'report:new-generation',
            0,
            null,
            new DateTimeImmutable('2026-12-15T00:00:00+00:00'),
            familyName: 'Family',
            language: 'en',
        );

        $executions = $this->createMock(CommandExecutionStoreInterface::class);
        $executions->expects(self::once())
            ->method('findUndeliveredForCommandAndChat')
            ->with(GenerateExpenseReportMessage::TYPE, 123456)
            ->willReturn([$execution]);
        $executions->expects(self::once())
            ->method('markDelivered')
            ->with($key, self::isInstanceOf(DateTimeImmutable::class));

        $sessionRepository = $this->createMock(ExpenseReportSessionRepositoryInterface::class);
        $sessionRepository->expects(self::once())
            ->method('find')
            ->with($sessionId, $familyId, $userId, 123456)
            ->willReturn($session);
        $familySettings = $this->createMock(ExpenseReportFamilySettingsProviderInterface::class);
        $familySettings->method('findForUser')->willReturn(
            new ExpenseReportFamilySettings(CurrencyCode::fromString('PLN'), Timezone::fromString('UTC'), null),
        );
        $sessionService = new ExpenseReportSessionService(
            $sessionRepository,
            $familySettings,
            $executions,
            new ExpenseReportAggregateSerializer(),
            new MockClock('2026-12-14T00:02:00+00:00'),
        );
        $translator = $this->createMock(TranslatorInterface::class);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::never())->method('sendMessage');
        $telegram->expects(self::never())->method('editMessageOrReplace');
        $delivery = new ExpenseReportOutcomeDelivery(
            $executions,
            $sessionService,
            new ExpenseReportAggregateSerializer(),
            new ExpenseReportResultScreen(
                $telegram,
                $translator,
                new ExpenseReportCallbackData(),
                new ExpenseReportResultPaginator(),
                new ExpenseReportResultTextBuilder($translator),
            ),
            new ExpenseReportRateRequirementsFinder($this->createMock(MessageBusDispatcherInterface::class)),
            new MockClock('2026-12-14T00:02:00+00:00'),
            $this->createMock(LoggerInterface::class),
        );

        self::assertFalse($delivery->deliverPendingForChat(123456));
    }

    public function testCompletedCommandPersistsAndDeliversResultCardOnce(): void
    {
        $familyId = FamilyId::fromString(Uuid::v7()->toRfc4122());
        $userId = UserId::fromString(Uuid::v7()->toRfc4122());
        $currency = CurrencyCode::fromString('PLN');
        $key = 'report:current';
        $session = new ExpenseReportSession(
            Uuid::v7()->toRfc4122(),
            $familyId,
            $userId,
            123456,
            $currency,
            new DateTimeImmutable('2026-03-01T00:00:00+00:00'),
            new DateTimeImmutable('2026-03-31T00:00:00+00:00'),
            ReportTimeGrouping::ENTIRE_PERIOD,
            false,
            false,
            0,
            [],
            $key,
            0,
            null,
            new DateTimeImmutable('2026-12-15T00:00:00+00:00'),
            familyName: 'Family',
            language: 'en',
            progressMessageId: 501,
        );
        $message = new GenerateExpenseReportMessage($session->id, $familyId, $userId, 123456, 0);
        $serializer = new ExpenseReportAggregateSerializer();
        $aggregate = new ExpenseReportAggregate(
            '2026-03-01',
            '2026-03-31',
            $currency,
            ReportTimeGrouping::ENTIRE_PERIOD,
            false,
            false,
            MoneyAmount::fromDecimal('10', $currency),
            1,
            0,
            [],
            [],
        );
        $execution = new CommandExecution(
            CommandExecutionId::generate(),
            $key,
            GenerateExpenseReportMessage::TYPE,
            $message->toPayload(),
            CommandExecutionStatus::SUCCEEDED,
            (new ExpenseReportGenerationOutcome(ExpenseReportGenerationStatus::GENERATED, $aggregate))
                ->toPayload($serializer),
            new DateTimeImmutable('2026-12-14T00:00:00+00:00'),
            new DateTimeImmutable('2026-12-14T00:01:00+00:00'),
            null,
        );
        $executions = $this->createMock(CommandExecutionStoreInterface::class);
        $executions->expects(self::exactly(2))->method('findByIdempotencyKey')->with($key)->willReturn($execution);
        $executions->expects(self::once())->method('markDelivered')->with($key, self::isInstanceOf(DateTimeImmutable::class));

        $sessionRepository = $this->createMock(ExpenseReportSessionRepositoryInterface::class);
        $storedSession = $session;
        $sessionRepository->method('find')->willReturnCallback(static function () use (&$storedSession): ExpenseReportSession {
            return $storedSession;
        });
        $sessionRepository->expects(self::exactly(2))
            ->method('save')
            ->willReturnCallback(static function (ExpenseReportSession $updated) use (&$storedSession): bool {
                self::assertTrue(
                    ($updated->result !== null && $updated->result->convertedSubtotal->toDecimalString() === '10')
                    || $updated->progressMessageId === 501,
                );
                $storedSession = $updated;

                return true;
            });
        $familySettings = $this->createMock(ExpenseReportFamilySettingsProviderInterface::class);
        $familySettings->method('findForUser')->willReturn(
            new ExpenseReportFamilySettings($currency, Timezone::fromString('UTC'), null),
        );
        $clock = new MockClock('2026-12-14T00:02:00+00:00');
        $sessionService = new ExpenseReportSessionService(
            $sessionRepository,
            $familySettings,
            $executions,
            $serializer,
            $clock,
        );
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('editMessageOrReplace')
            ->willReturn(501);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $id): string => $id);
        $resultScreen = new ExpenseReportResultScreen(
            $telegram,
            $translator,
            new ExpenseReportCallbackData(),
            new ExpenseReportResultPaginator(),
            new ExpenseReportResultTextBuilder($translator),
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');
        $delivery = new ExpenseReportOutcomeDelivery(
            $executions,
            $sessionService,
            $serializer,
            $resultScreen,
            new ExpenseReportRateRequirementsFinder($this->createMock(MessageBusDispatcherInterface::class)),
            $clock,
            $logger,
        );

        $delivery->deliverByIdempotencyKey($key);

        self::assertSame($aggregate->convertedSubtotal->toDecimalString(), $storedSession->result?->convertedSubtotal->toDecimalString());
        self::assertSame(501, $storedSession->progressMessageId);
    }
}
