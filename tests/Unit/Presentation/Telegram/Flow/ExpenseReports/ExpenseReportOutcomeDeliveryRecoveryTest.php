<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Application\Query\FamilySettingsView;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportCallbackData;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportInteractionState;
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
use App\Reporting\Application\Message\ExpenseReportProcessingStatus;
use App\Reporting\Application\Message\GenerateExpenseReportMessage;
use App\Reporting\Application\Result\ExpenseReportAggregate;
use App\Reporting\Application\Result\ExpenseReportRateRequirements;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Contracts\Translation\TranslatorInterface;

#[CoversClass(ExpenseReportOutcomeDelivery::class)]
final class ExpenseReportOutcomeDeliveryRecoveryTest extends TestCase
{
    public function testBackgroundDeliveryKeepsOutcomePendingWhenAnotherReportIsActive(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $reportId = ExpenseReportId::generate();
        $activeReportId = ExpenseReportId::generate();
        $generationRevision = 4;
        $message = new GenerateExpenseReportMessage($reportId, $familyId, $userId, $generationRevision);
        $currency = CurrencyCode::fromString('PLN');
        $aggregate = $this->createAggregate();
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
            $generationRevision + 1,
            [],
            ExpenseReportStatus::GENERATED,
            $aggregate,
            null,
        );
        $execution = new CommandExecution(
            \App\Core\Domain\ValueObject\CommandExecutionId::generate(),
            $message->idempotencyKey(),
            GenerateExpenseReportMessage::TYPE,
            $message->toPayload(),
            CommandExecutionStatus::SUCCEEDED,
            ['status' => ExpenseReportProcessingStatus::GENERATED->value, 'unavailable_currencies' => []],
            new DateTimeImmutable('2026-12-20T12:00:00+00:00'),
            new DateTimeImmutable('2026-12-20T12:01:00+00:00'),
            null,
        );
        $executions = $this->createMock(CommandExecutionStoreInterface::class);
        $executions->expects(self::once())
            ->method('findByIdempotencyKey')
            ->with($message->idempotencyKey())
            ->willReturn($execution);
        $executions->expects(self::never())->method('markDelivered');
        $reports = $this->createMock(ExpenseReportServiceInterface::class);
        $reports->expects(self::once())
            ->method('find')
            ->with((string) $reportId, $familyId, $userId)
            ->willReturn($view);
        $redis = new InMemoryTelegramChatFenceTestRedisClient();
        $telegramState = new ExpenseReportTelegramState(
            $reportId,
            $familyId,
            $userId,
            123456,
            123456,
            'en',
            'Family',
            501,
            $view->revision,
        );
        $telegramStates = TelegramReportStateRepositoryTestFactory::create($redis, $telegramState);
        $telegramStates->save($telegramState);
        $interactionStates = new InMemoryUserInteractionStateRepository(new UserInteractionState(
            123456,
            ExpenseReportInteractionState::FLOW,
            ExpenseReportInteractionState::PROCESSING,
            ['report_id' => (string) $activeReportId],
        ));
        $presenter = $this->createMock(ExpenseReportSessionPresenterInterface::class);
        $presenter->expects(self::never())->method('createRecoveryDeliveryState');
        $presenter->expects(self::never())->method('presentForDelivery');
        $presenter->expects(self::never())->method('saveDeliveryInteraction');
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::never())->method('sendMessage');
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $id): string => $id);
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

    /**
     * @param array<string, mixed>|null $outcomePayload
     */
    #[DataProvider('recoverableOutcomes')]
    public function testMissingTelegramPointerCanBeRecoveredFromReportsCommand(
        CommandExecutionStatus $executionStatus,
        ?array $outcomePayload,
        ExpenseReportStatus $reportStatus,
        string $expectedStep,
    ): void {
        $family = Family::create(
            'Family',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('PLN'),
        );
        $user = new User(123456);
        $context = new TelegramFamilyMemberContext(
            new TelegramUserContext($user, 'en', 123456, 123456),
            FamilySettingsView::fromFamily($family),
        );
        $familyId = $family->getId();
        $userId = $user->getId();
        $reportId = ExpenseReportId::generate();
        $generationRevision = 4;
        $message = new GenerateExpenseReportMessage($reportId, $familyId, $userId, $generationRevision);
        $aggregate = $reportStatus === ExpenseReportStatus::GENERATED
            ? $this->createAggregate()
            : null;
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
            $generationRevision + 1,
            [],
            $reportStatus,
            $aggregate,
            $reportStatus === ExpenseReportStatus::FAILED ? ExpenseReportFailureReason::PROCESSING_FAILED : null,
        );
        $execution = new CommandExecution(
            \App\Core\Domain\ValueObject\CommandExecutionId::generate(),
            $message->idempotencyKey(),
            GenerateExpenseReportMessage::TYPE,
            $message->toPayload(),
            $executionStatus,
            $outcomePayload,
            new DateTimeImmutable('2026-12-20T12:00:00+00:00'),
            new DateTimeImmutable('2026-12-20T12:01:00+00:00'),
            null,
        );
        $executions = $this->createMock(CommandExecutionStoreInterface::class);
        $executions->expects(self::once())
            ->method('findUndeliveredForCommandAndUserAndFamily')
            ->with(GenerateExpenseReportMessage::TYPE, (string) $userId, (string) $familyId)
            ->willReturn([$execution]);
        $executions->expects(self::once())
            ->method('markDelivered')
            ->with($message->idempotencyKey(), self::isInstanceOf(DateTimeImmutable::class));
        $generation = $this->createMock(ExpenseReportGenerationServiceInterface::class);
        $generation->expects($executionStatus === CommandExecutionStatus::FAILED ? self::once() : self::never())
            ->method('markFailedAfterRetries')
            ->with(
                $reportId,
                $familyId,
                $userId,
                $generationRevision,
                ExpenseReportFailureReason::PROCESSING_FAILED,
            )
            ->willReturn($view);
        $reports = $this->createMock(ExpenseReportServiceInterface::class);
        $reports->expects(self::once())
            ->method('find')
            ->with((string) $reportId, $familyId, $userId)
            ->willReturn($view);
        $telegramState = new ExpenseReportTelegramState(
            $reportId,
            $familyId,
            $userId,
            $context->telegramUserId,
            $context->chatId,
            $context->language,
            $context->activeFamily->name,
            null,
            $view->revision,
        );
        $session = new ExpenseReportSession(
            (string) $reportId,
            $familyId,
            $userId,
            $context->chatId,
            $view->reportingCurrency,
            $view->periodStart,
            $view->periodEnd,
            $view->timeGrouping,
            $view->groupByStore,
            $view->groupByCategory,
            $view->revision,
            $view->rateChoices,
            $view->result,
            false,
            $context->activeFamily->name,
            $context->language,
            null,
            null,
            [],
            $view->status,
            $generationRevision,
        );
        $presenter = $this->createMock(ExpenseReportSessionPresenterInterface::class);
        $presenter->expects(self::once())
            ->method('createRecoveryDeliveryState')
            ->with($view, $context)
            ->willReturn($telegramState);
        $presenter->expects(self::once())
            ->method('presentForDelivery')
            ->with($view, $telegramState, null)
            ->willReturn($session);
        $extraData = $executionStatus === CommandExecutionStatus::FAILED
            ? ['message_key' => 'expense.report.technical_failure', 'has_rate_choices' => false]
            : [];
        $presenter->expects(self::once())
            ->method('saveDeliveryInteraction')
            ->with($telegramState, $session, $expectedStep, 502, $extraData);

        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('sendMessage')
            ->with(123456, self::isType('string'), self::isType('array'))
            ->willReturn(['ok' => true, 'result' => ['message_id' => 502]]);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $id): string => $id);
        $resultScreen = new ExpenseReportResultScreen(
            $telegram,
            $translator,
            new ExpenseReportCallbackData(),
            new ExpenseReportResultPaginator(),
            new ExpenseReportResultTextBuilder($translator),
        );
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects($executionStatus === CommandExecutionStatus::FAILED ? self::once() : self::never())
            ->method('dispatchQuery')
            ->willReturn(new ExpenseReportRateRequirements(0, []));
        $delivery = new ExpenseReportOutcomeDelivery(
            $executions,
            $reports,
            $generation,
            TelegramReportStateRepositoryTestFactory::create(new InMemoryTelegramChatFenceTestRedisClient()),
            new InMemoryUserInteractionStateRepository(null),
            new InMemoryTelegramChatFenceCoordinator(),
            $presenter,
            $resultScreen,
            new ExpenseReportRateRequirementsFinder($messageBus),
            new MockClock('2026-12-20T12:01:00+00:00'),
            new NullLogger(),
        );

        self::assertTrue($delivery->deliverPendingForUser($context));
    }

    /**
     * @return iterable<string, array{CommandExecutionStatus, array<string, mixed>|null, ExpenseReportStatus, string}>
     */
    public static function recoverableOutcomes(): iterable
    {
        yield 'generated report' => [
            CommandExecutionStatus::SUCCEEDED,
            ['status' => ExpenseReportProcessingStatus::GENERATED->value, 'unavailable_currencies' => []],
            ExpenseReportStatus::GENERATED,
            ExpenseReportInteractionState::RESULT,
        ];
        yield 'terminal failure' => [
            CommandExecutionStatus::FAILED,
            null,
            ExpenseReportStatus::FAILED,
            ExpenseReportInteractionState::OUTCOME_ERROR,
        ];
    }

    private function createAggregate(): ExpenseReportAggregate
    {
        $currency = CurrencyCode::fromString('PLN');

        return new ExpenseReportAggregate(
            '2026-12-01',
            '2026-12-31',
            $currency,
            ReportTimeGrouping::DAY,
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
