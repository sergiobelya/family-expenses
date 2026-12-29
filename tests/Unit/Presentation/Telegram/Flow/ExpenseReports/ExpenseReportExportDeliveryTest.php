<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Domain\ValueObject\CommandExecutionId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\UserId;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportCallbackData;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportExportDelivery;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportExportOutcomeDelivery;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportInteractionState;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportResultPaginator;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportResultScreen;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportResultTextBuilder;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportSession;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportSessionPresenterInterface;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportTelegramState;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\Interaction\UserInteractionStateRepositoryInterface;
use App\Reporting\Application\Api\ExpenseReportExportServiceInterface;
use App\Reporting\Application\Api\ExpenseReportServiceInterface;
use App\Reporting\Application\Export\ExpenseReportCsvExporter;
use App\Reporting\Application\Export\ExpenseReportExportFormat;
use App\Reporting\Application\Export\ExpenseReportXlsxExporter;
use App\Reporting\Application\Export\ExpenseReportXlsxExporterInterface;
use App\Reporting\Application\Message\ExportExpenseReportMessage;
use App\Reporting\Application\Result\ExpenseReportAggregate;
use App\Reporting\Application\Result\ExpenseReportView;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use App\Tests\Fixtures\InMemoryTelegramChatFenceTestRedisClient;
use App\Tests\Fixtures\InMemoryTelegramChatFenceCoordinator;
use App\Tests\Fixtures\TelegramReportStateRepositoryTestFactory;
use DateTimeImmutable;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ExpenseReportExportDeliveryTest extends TestCase
{
    public function testFailedWorkerOutcomeShowsRetryAndMarksOutcomeDelivered(): void
    {
        $keyboard = $this->deliverExportOutcome(CommandExecutionStatus::FAILED, null);

        self::assertSame(['cr', 'rr'], $this->callbackActions($keyboard));
    }

    public function testTelegramRejectionShowsRetryAndKeepsOutcomeUndelivered(): void
    {
        $keyboard = $this->deliverExportOutcome(CommandExecutionStatus::SUCCEEDED, false);

        self::assertSame(['cr', 'rr'], $this->callbackActions($keyboard));
    }

    public function testXlsxTelegramRejectionUsesXlsxDeliveryMetadata(): void
    {
        $keyboard = $this->deliverExportOutcome(
            CommandExecutionStatus::SUCCEEDED,
            false,
            ExpenseReportExportFormat::XLSX,
        );

        self::assertSame(['cr', 'rr'], $this->callbackActions($keyboard));
    }

    public function testXlsxSuccessSendsWorkbookAndMarksOutcomeDelivered(): void
    {
        $keyboard = $this->deliverExportOutcome(
            CommandExecutionStatus::SUCCEEDED,
            true,
            ExpenseReportExportFormat::XLSX,
        );

        self::assertContains('ex', $this->callbackActions($keyboard));
    }

    public function testXlsxPreparationFailureShowsRetryAndMarksErrorNoticeDelivered(): void
    {
        $keyboard = $this->deliverExportOutcome(
            CommandExecutionStatus::SUCCEEDED,
            null,
            ExpenseReportExportFormat::XLSX,
            true,
        );

        self::assertSame(['cr', 'rr'], $this->callbackActions($keyboard));
    }

    /** @return array<string, mixed>|null */
    private function deliverExportOutcome(
        CommandExecutionStatus $executionStatus,
        ?bool $documentAccepted,
        ExpenseReportExportFormat $format = ExpenseReportExportFormat::CSV,
        bool $xlsxExportFails = false,
    ): ?array {
        $familyId = FamilyId::fromString(Uuid::v7()->toRfc4122());
        $userId = UserId::fromString(Uuid::v7()->toRfc4122());
        $reportId = ExpenseReportId::fromString(Uuid::v7()->toRfc4122());
        $requestId = str_repeat('e', 32);
        $message = new ExportExpenseReportMessage($format, $reportId, $familyId, $userId, 3, $requestId);
        $execution = new CommandExecution(
            CommandExecutionId::fromString(Uuid::v7()->toRfc4122()),
            $message->idempotencyKey(),
            $message->getCommandType(),
            $message->toPayload(),
            $executionStatus,
            $executionStatus === CommandExecutionStatus::FAILED
                ? ['error' => 'processing_failed']
                : ['status' => 'ready'],
            new DateTimeImmutable('2026-03-31T12:00:00+00:00'),
            new DateTimeImmutable('2026-03-31T12:01:00+00:00'),
            null,
        );
        $currency = CurrencyCode::fromString('PLN');
        $aggregate = new ExpenseReportAggregate(
            '2026-03-01',
            '2026-03-31',
            $currency,
            ReportTimeGrouping::DAY,
            false,
            false,
            MoneyAmount::fromMinorUnitsAllowZero('1000', $currency),
            1,
            0,
            [],
            [],
        );
        $view = new ExpenseReportView(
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
        $telegramState = new ExpenseReportTelegramState(
            $reportId,
            $familyId,
            $userId,
            123456,
            654321,
            'en',
            'Family',
            77,
            3,
        );
        $redis = new InMemoryTelegramChatFenceTestRedisClient();
        $telegramStates = TelegramReportStateRepositoryTestFactory::create($redis, $telegramState);
        $telegramStates->save($telegramState);
        $interactionState = new UserInteractionState(123456, ExpenseReportInteractionState::FLOW, ExpenseReportInteractionState::EXPORT_PROCESSING, [
            'report_id' => (string) $reportId,
            'report_revision' => 3,
            'export_request_id' => $requestId,
            'return_page' => 2,
            'export_format' => $format->value,
        ]);
        $interactionStates = $this->createMock(UserInteractionStateRepositoryInterface::class);
        $interactionStates->expects(self::once())->method('get')->with(123456)->willReturn($interactionState);

        $session = new ExpenseReportSession(
            (string) $reportId,
            $familyId,
            $userId,
            654321,
            $currency,
            new DateTimeImmutable('2026-03-01T00:00:00+00:00'),
            new DateTimeImmutable('2026-03-31T00:00:00+00:00'),
            ReportTimeGrouping::DAY,
            false,
            false,
            3,
            [],
            $aggregate,
            false,
            'Family',
            'en',
            null,
            77,
            [],
            ExpenseReportStatus::GENERATED,
        );
        $presenter = $this->createMock(ExpenseReportSessionPresenterInterface::class);
        $presenter->expects(self::once())
            ->method('presentForDelivery')
            ->with($view, $telegramState, $interactionState)
            ->willReturn($session);
        if ($documentAccepted === true) {
            $presenter->expects(self::once())
                ->method('saveDeliveryInteraction')
                ->with(
                    $telegramState,
                    $session,
                    ExpenseReportInteractionState::RESULT,
                    88,
                    ['page' => 2],
                );
        } else {
            $presenter->expects(self::once())
                ->method('saveDeliveryInteraction')
                ->with(
                    $telegramState,
                    $session,
                    ExpenseReportInteractionState::EXPORT_ERROR,
                    88,
                    [
                        'return_page' => 2,
                        'export_request_id' => $requestId,
                        'export_format' => $format->value,
                        'export_delivery_failed' => $documentAccepted === false,
                    ],
                );
        }

        $keyboard = null;
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        if ($documentAccepted === null) {
            $telegram->expects(self::never())->method('sendDocument');
        } else {
            $telegram->expects(self::once())
                ->method('sendDocument')
                ->with(
                    654321,
                    'expense-report-2026-03-01-2026-03-31.' . $format->extension(),
                    $format === ExpenseReportExportFormat::XLSX
                        ? self::callback(static fn(string $contents): bool => str_starts_with($contents, 'PK'))
                        : self::isType('string'),
                    $format->mimeType(),
                )
                ->willReturn(['ok' => $documentAccepted]);
        }
        $failureKey = $xlsxExportFails
            ? 'expense.report.export_xlsx_failed'
            : ($executionStatus === CommandExecutionStatus::FAILED
            ? ($format === ExpenseReportExportFormat::CSV
                ? 'expense.report.export_failed'
                : 'expense.report.export_xlsx_failed')
            : ($format === ExpenseReportExportFormat::CSV
                ? 'expense.report.export_delivery_failed'
                : 'expense.report.export_xlsx_delivery_failed'));
        $telegram->expects(self::once())
            ->method('editMessageOrReplace')
            ->with(
                654321,
                77,
                $documentAccepted === true ? self::isType('string') : $failureKey,
                self::callback(static function (array $replyMarkup) use (&$keyboard): bool {
                    $keyboard = $replyMarkup;

                    return true;
                }),
                $documentAccepted === true ? self::isType('string') : $failureKey,
            )
            ->willReturn(88);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $id): string => $id);
        $screen = new ExpenseReportResultScreen(
            $telegram,
            $translator,
            new ExpenseReportCallbackData(),
            new ExpenseReportResultPaginator(),
            new ExpenseReportResultTextBuilder($translator),
        );
        $executions = $this->createMock(CommandExecutionStoreInterface::class);
        $executions->expects(self::once())
            ->method('findByIdempotencyKey')
            ->with($message->idempotencyKey())
            ->willReturn($execution);
        if ($executionStatus === CommandExecutionStatus::FAILED || $documentAccepted === true || $xlsxExportFails) {
            $executions->expects(self::once())
                ->method('markDelivered')
                ->with($message->idempotencyKey(), self::isInstanceOf(DateTimeImmutable::class));
        } else {
            $executions->expects(self::never())->method('markDelivered');
        }
        $reports = $this->createMock(ExpenseReportServiceInterface::class);
        $reports->expects(self::once())->method('find')->willReturn($view);

        $xlsxExporter = $this->createMock(ExpenseReportXlsxExporterInterface::class);
        if ($xlsxExportFails) {
            $xlsxExporter->expects(self::once())
                ->method('export')
                ->willThrowException(new RuntimeException('Workbook rendering failed.'));
        } elseif ($format === ExpenseReportExportFormat::XLSX) {
            $xlsxExporter = new ExpenseReportXlsxExporter();
        }
        $outcomeDelivery = new ExpenseReportExportOutcomeDelivery(
            $executions,
            $reports,
            new ExpenseReportCsvExporter(),
            $xlsxExporter,
            $telegramStates,
            $interactionStates,
            new InMemoryTelegramChatFenceCoordinator(),
            $presenter,
            $screen,
            $telegram,
            new MockClock('2026-03-31T12:02:00+00:00'),
            $translator,
            new NullLogger(),
        );
        $delivery = new ExpenseReportExportDelivery(
            $executions,
            $this->createMock(ExpenseReportExportServiceInterface::class),
            $reports,
            $interactionStates,
            $presenter,
            $screen,
            $outcomeDelivery,
        );
        $delivery->deliverByIdempotencyKey($message->idempotencyKey());

        return $keyboard;
    }

    /** @param array<string, mixed>|null $keyboard
     *  @return list<string>
     */
    private function callbackActions(?array $keyboard): array
    {
        self::assertIsArray($keyboard);
        $actions = [];
        foreach ($keyboard['inline_keyboard'] ?? [] as $row) {
            foreach ($row as $button) {
                $callback = (new ExpenseReportCallbackData())->parse($button['callback_data'] ?? null);
                if ($callback !== null) {
                    $actions[] = $callback->action;
                }
            }
        }

        return $actions;
    }
}
