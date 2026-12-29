<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportCallbackData;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportOutcomeDelivery;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportRateRequirementsFinder;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportResultPaginator;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportResultScreen;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportResultTextBuilder;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportSession;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportSessionPresenterInterface;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportTelegramState;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Reporting\Application\Api\ExpenseReportGenerationServiceInterface;
use App\Reporting\Application\Api\ExpenseReportServiceInterface;
use App\Reporting\Application\Message\GenerateExpenseReportMessage;
use App\Reporting\Application\Result\ExpenseReportView;
use App\Reporting\Domain\ValueObject\ExpenseReportFailureReason;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use App\Tests\Fixtures\InMemoryTelegramChatFenceTestRedisClient;
use App\Tests\Fixtures\InMemoryTelegramChatFenceCoordinator;
use App\Tests\Fixtures\TelegramReportStateRepositoryTestFactory;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Contracts\Translation\TranslatorInterface;

#[CoversClass(ExpenseReportOutcomeDelivery::class)]
final class ExpenseReportOutcomeDeliverySettingsChangedTest extends TestCase
{
    public function testSettingsChangedOutcomeIsDeliveredAfterDraftSettingsAreSynchronized(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $reportId = ExpenseReportId::generate();
        $generationRevision = 4;
        $message = new GenerateExpenseReportMessage($reportId, $familyId, $userId, $generationRevision);
        $execution = new CommandExecution(
            \App\Core\Domain\ValueObject\CommandExecutionId::generate(),
            $message->idempotencyKey(),
            GenerateExpenseReportMessage::TYPE,
            $message->toPayload(),
            CommandExecutionStatus::SUCCEEDED,
            ['status' => 'settings_changed', 'unavailable_currencies' => []],
            new DateTimeImmutable('2026-12-20T12:00:00+00:00'),
            new DateTimeImmutable('2026-12-20T12:00:01+00:00'),
            null,
        );
        $currency = CurrencyCode::fromString('PLN');
        $view = new ExpenseReportView(
            $reportId,
            $familyId,
            $userId,
            $currency,
            new DateTimeImmutable('2026-12-01'),
            new DateTimeImmutable('2026-12-31'),
            ReportTimeGrouping::DAY,
            false,
            false,
            $generationRevision + 2,
            [],
            ExpenseReportStatus::DRAFT,
            null,
            null,
        );
        $telegramState = new ExpenseReportTelegramState($reportId, $familyId, $userId, 123456, 123456, 'en', 'Family', 501, 6);
        $executions = $this->createMock(CommandExecutionStoreInterface::class);
        $executions->expects(self::once())
            ->method('findByIdempotencyKey')
            ->with($message->idempotencyKey())
            ->willReturn($execution);
        $executions->expects(self::once())
            ->method('markDelivered')
            ->with($message->idempotencyKey(), self::isInstanceOf(DateTimeImmutable::class));
        $reports = $this->createMock(ExpenseReportServiceInterface::class);
        $reports->expects(self::once())
            ->method('find')
            ->with((string) $reportId, $familyId, $userId)
            ->willReturn($view);
        $interactionState = new UserInteractionState(
            123456,
            'expense_report',
            'processing',
            ['report_id' => (string) $reportId],
        );
        $interactionStates = new InMemoryUserInteractionStateRepository($interactionState);
        $session = new ExpenseReportSession(
            (string) $reportId,
            $familyId,
            $userId,
            123456,
            $currency,
            $view->periodStart,
            $view->periodEnd,
            ReportTimeGrouping::DAY,
            false,
            false,
            $view->revision,
            [],
            null,
            false,
            'Family',
            'en',
            null,
            501,
            [],
            ExpenseReportStatus::DRAFT,
        );
        $presenter = $this->createMock(ExpenseReportSessionPresenterInterface::class);
        $presenter->expects(self::once())
            ->method('presentForDelivery')
            ->with($view, $telegramState, $interactionState)
            ->willReturn($session);
        $presenter->expects(self::once())
            ->method('saveDeliveryInteraction')
            ->with(
                $telegramState,
                $session,
                'outcome_error',
                502,
                ['message_key' => 'expense.report.settings_changed', 'has_rate_choices' => false],
            );
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('editMessageOrReplace')
            ->with(123456, 501, self::isType('string'), self::isType('array'), self::isType('string'))
            ->willReturn(502);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $id): string => $id);
        $resultScreen = new ExpenseReportResultScreen(
            $telegram,
            $translator,
            new ExpenseReportCallbackData(),
            new ExpenseReportResultPaginator(),
            new ExpenseReportResultTextBuilder($translator),
        );
        $redis = new InMemoryTelegramChatFenceTestRedisClient();
        $telegramStates = TelegramReportStateRepositoryTestFactory::create($redis, $telegramState);
        $telegramStates->save($telegramState);
        $delivery = new ExpenseReportOutcomeDelivery(
            $executions,
            $reports,
            $this->createMock(ExpenseReportGenerationServiceInterface::class),
            $telegramStates,
            $interactionStates,
            new InMemoryTelegramChatFenceCoordinator(),
            $presenter,
            $resultScreen,
            new ExpenseReportRateRequirementsFinder($this->createMock(MessageBusDispatcherInterface::class)),
            new MockClock('2026-12-20T12:01:00+00:00'),
            new NullLogger(),
        );

        $delivery->deliverByIdempotencyKey($message->idempotencyKey());
        self::assertSame([123456], $interactionStates->readUserIds());
    }

    public function testOlderTerminalFailureIsDiscardedWhenReportHasNewGeneration(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $reportId = ExpenseReportId::generate();
        $generationRevision = 4;
        $message = new GenerateExpenseReportMessage($reportId, $familyId, $userId, $generationRevision);
        $execution = new CommandExecution(
            \App\Core\Domain\ValueObject\CommandExecutionId::generate(),
            $message->idempotencyKey(),
            GenerateExpenseReportMessage::TYPE,
            $message->toPayload(),
            CommandExecutionStatus::FAILED,
            null,
            new DateTimeImmutable('2026-12-20T12:00:00+00:00'),
            new DateTimeImmutable('2026-12-20T12:01:00+00:00'),
            null,
        );
        $view = new ExpenseReportView(
            $reportId,
            $familyId,
            $userId,
            CurrencyCode::fromString('PLN'),
            new DateTimeImmutable('2026-12-01'),
            new DateTimeImmutable('2026-12-31'),
            ReportTimeGrouping::DAY,
            false,
            false,
            $generationRevision + 2,
            [],
            ExpenseReportStatus::GENERATING,
            null,
            null,
        );
        $executions = $this->createMock(CommandExecutionStoreInterface::class);
        $executions->expects(self::once())
            ->method('findByIdempotencyKey')
            ->with($message->idempotencyKey())
            ->willReturn($execution);
        $executions->expects(self::once())
            ->method('markDelivered')
            ->with($message->idempotencyKey(), self::isInstanceOf(DateTimeImmutable::class));
        $generation = $this->createMock(ExpenseReportGenerationServiceInterface::class);
        $generation->expects(self::once())
            ->method('markFailedAfterRetries')
            ->with(
                $reportId,
                $familyId,
                $userId,
                $generationRevision,
                ExpenseReportFailureReason::PROCESSING_FAILED,
            )
            ->willReturn(null);
        $reports = $this->createMock(ExpenseReportServiceInterface::class);
        $reports->expects(self::once())
            ->method('find')
            ->with((string) $reportId, $familyId, $userId)
            ->willReturn($view);
        $interactionStates = new InMemoryUserInteractionStateRepository(null);
        $presenter = $this->createMock(ExpenseReportSessionPresenterInterface::class);
        $presenter->expects(self::never())->method('presentForDelivery');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::never())->method('editMessageOrReplace');
        $translator = $this->createMock(TranslatorInterface::class);
        $resultScreen = new ExpenseReportResultScreen(
            $telegram,
            $translator,
            new ExpenseReportCallbackData(),
            new ExpenseReportResultPaginator(),
            new ExpenseReportResultTextBuilder($translator),
        );
        $delivery = new ExpenseReportOutcomeDelivery(
            $executions,
            $reports,
            $generation,
            TelegramReportStateRepositoryTestFactory::create(new InMemoryTelegramChatFenceTestRedisClient()),
            $interactionStates,
            new InMemoryTelegramChatFenceCoordinator(),
            $presenter,
            $resultScreen,
            new ExpenseReportRateRequirementsFinder($this->createMock(MessageBusDispatcherInterface::class)),
            new MockClock('2026-12-20T12:01:00+00:00'),
            new NullLogger(),
        );

        $delivery->deliverByIdempotencyKey($message->idempotencyKey());
        self::assertSame([], $interactionStates->readUserIds());
    }
}
