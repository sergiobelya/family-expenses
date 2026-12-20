<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Application\Message\AsyncCommandQueueInterface;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Core\Infrastructure\Persistence\Redis\UserInteractionState;
use App\Core\Infrastructure\Persistence\Redis\UserInteractionStateRepository;
use App\Family\Application\Query\FamilySettingsView;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\Expense\ManualExpenseRateParser;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportCallbackData;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportFlowHandler;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportInteractionState;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportMonthPicker;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportOutcomeDeliveryInterface;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportPeriodParser;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportRateChoiceFlow;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportRateChoiceScreen;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportRateChoiceSelection;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportRateRequirementsFinder;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportResultFlow;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportResultPaginator;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportResultScreen;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportResultTextBuilder;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportScreen;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportSettingsFlow;
use App\Reporting\Application\Query\GetExpenseReportRateRequirementsQuery;
use App\Reporting\Application\Session\ExpenseReportAggregateSerializer;
use App\Reporting\Application\Session\ExpenseReportGenerationService;
use App\Reporting\Application\Session\ExpenseReportSession;
use App\Reporting\Application\Session\ExpenseReportSessionRepositoryInterface;
use App\Reporting\Application\Session\ExpenseReportSessionService;
use App\Reporting\Application\Settings\ExpenseReportFamilySettings;
use App\Reporting\Application\Settings\ExpenseReportFamilySettingsProviderInterface;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Predis\ClientInterface;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ExpenseReportFlowHandlerTest extends TestCase
{
    public function testCurrentMonthCallbackIsAcknowledgedBeforeAReportReadCanFail(): void
    {
        $family = Family::create(
            'Family',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('PLN'),
        );
        $user = new User(123456);
        $familyId = $family->getId();
        $userId = $user->getId();
        $session = new ExpenseReportSession(
            Uuid::v7()->toRfc4122(),
            $familyId,
            $userId,
            123456,
            CurrencyCode::fromString('PLN'),
            new DateTimeImmutable('2026-03-01', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-03-31', new DateTimeZone('UTC')),
            ReportTimeGrouping::DAY,
            false,
            false,
            4,
            [],
            null,
            0,
            null,
            new DateTimeImmutable('2026-12-14T12:00:00+00:00'),
        );
        $events = [];

        $sessionRepository = $this->createMock(ExpenseReportSessionRepositoryInterface::class);
        $sessionRepository->expects(self::exactly(2))
            ->method('find')
            ->willReturn($session);
        $sessionRepository->expects(self::once())
            ->method('save')
            ->willReturnCallback(static function (
                ExpenseReportSession $updated,
                int $expectedRevision,
                ?string $expectedGenerationKey,
            ) use (&$events): bool {
                self::assertSame('2026-12-01', $updated->periodStart->format('Y-m-d'));
                self::assertSame('2026-12-31', $updated->periodEnd->format('Y-m-d'));
                $events[] = 'settings_saved';

                return true;
            });

        $familySettings = $this->createMock(ExpenseReportFamilySettingsProviderInterface::class);
        $familySettings->method('findForUser')->willReturn(new ExpenseReportFamilySettings(
            CurrencyCode::fromString('PLN'),
            Timezone::fromString('UTC'),
            null,
        ));
        $clock = $this->createMock(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('2026-12-14T12:00:00+00:00'));
        $queue = $this->createMock(AsyncCommandQueueInterface::class);
        $executions = $this->createMock(CommandExecutionStoreInterface::class);
        $serializer = new ExpenseReportAggregateSerializer();
        $sessionService = new ExpenseReportSessionService(
            $sessionRepository,
            $familySettings,
            $executions,
            $serializer,
            $clock,
        );
        $generationService = new ExpenseReportGenerationService(
            $sessionRepository,
            $familySettings,
            $queue,
            $executions,
            $serializer,
        );

        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects(self::once())
            ->method('answerCallbackQuery')
            ->with('callback-id')
            ->willReturnCallback(static function () use (&$events): bool {
                $events[] = 'callback_acknowledged';

                return true;
            });
        $telegramClient->expects(self::never())->method('editMessageOrReplace');

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $id): string => $id);
        $callbackData = new ExpenseReportCallbackData();
        $screen = new ExpenseReportScreen($telegramClient, $translator, $callbackData);
        $interactionStates = new UserInteractionStateRepository($this->createMock(ClientInterface::class));
        $queryBus = $this->createMock(MessageBusDispatcherInterface::class);
        $queryBus->expects(self::once())
            ->method('dispatchQuery')
            ->willReturnCallback(static function (object $query) use (&$events): never {
                self::assertInstanceOf(GetExpenseReportRateRequirementsQuery::class, $query);
                self::assertSame('2026-12-01', $query->periodStart->format('Y-m-d'));
                $events[] = 'report_query_started';

                throw new RuntimeException('Report read failed.');
            });

        $requirementsFinder = new ExpenseReportRateRequirementsFinder($queryBus);
        $settingsFlow = new ExpenseReportSettingsFlow(
            $telegramClient,
            $sessionService,
            new ExpenseReportPeriodParser($clock),
            new ExpenseReportMonthPicker(new ExpenseReportPeriodParser($clock), $screen, $interactionStates),
            $requirementsFinder,
            $screen,
            $interactionStates,
            $translator,
        );
        $rateChoiceFlow = new ExpenseReportRateChoiceFlow(
            $sessionService,
            $generationService,
            $requirementsFinder,
            new ExpenseReportRateChoiceSelection($requirementsFinder, $sessionService),
            $screen,
            new ExpenseReportRateChoiceScreen($telegramClient, $translator, $callbackData),
            new ManualExpenseRateParser(),
            $interactionStates,
            $settingsFlow,
        );
        $handler = new ExpenseReportFlowHandler(
            $telegramClient,
            $sessionService,
            $callbackData,
            $settingsFlow,
            $rateChoiceFlow,
            new ExpenseReportResultFlow(
                $sessionService,
                $generationService,
                new ExpenseReportResultScreen(
                    $telegramClient,
                    $translator,
                    $callbackData,
                    new ExpenseReportResultPaginator(),
                    new ExpenseReportResultTextBuilder($translator),
                ),
                $settingsFlow,
                $rateChoiceFlow,
            ),
            $this->createMock(ExpenseReportOutcomeDeliveryInterface::class),
            $translator,
        );
        $context = new TelegramFamilyMemberContext(
            new TelegramUserContext($user, 'en', 123456, 123456),
            FamilySettingsView::fromFamily($family),
        );
        $state = new UserInteractionState(123456, ExpenseReportInteractionState::FLOW, ExpenseReportInteractionState::SETTINGS, [
            'session_id' => $session->id,
            'chat_id' => 123456,
            'message_id' => 501,
        ]);
        $update = TelegramUpdate::fromArray([
            'update_id' => 1,
            'callback_query' => [
                'id' => 'callback-id',
                'from' => ['id' => 123456],
                'message' => ['message_id' => 501, 'chat' => ['id' => 123456]],
                'data' => $callbackData->build('t', $session->id, $session->revision),
            ],
        ]);

        try {
            $handler->handle($update, $context, $state);
            self::fail('The report read failure should be propagated.');
        } catch (RuntimeException $exception) {
            self::assertSame('Report read failed.', $exception->getMessage());
        }

        self::assertSame(['callback_acknowledged', 'settings_saved', 'report_query_started'], $events);
    }
}
