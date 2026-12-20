<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Application\Message\AsyncCommandQueueInterface;
use App\Core\Domain\ValueObject\CommandExecutionId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Core\Infrastructure\Persistence\Redis\UserInteractionStateRepository;
use App\Family\Application\Query\FamilySettingsView;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\Flow\Expense\ManualExpenseRateParser;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportCallbackData;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportMonthPicker;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportPeriodParser;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportRateChoiceFlow;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportRateChoiceScreen;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportRateChoiceSelection;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportRateRequirementsFinder;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportScreen;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportSettingsFlow;
use App\Reporting\Application\Message\GenerateExpenseReportMessage;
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
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ExpenseReportGenerationOrderingTest extends TestCase
{
    public function testProgressIsPersistedBeforeQueueCanCompleteTheReport(): void
    {
        $family = Family::create(
            'Family',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('PLN'),
        );
        $user = new User(123456);
        $session = new ExpenseReportSession(
            Uuid::v7()->toRfc4122(),
            $family->getId(),
            $user->getId(),
            123456,
            CurrencyCode::fromString('PLN'),
            new DateTimeImmutable('2026-12-01', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-12-31', new DateTimeZone('UTC')),
            ReportTimeGrouping::DAY,
            false,
            false,
            0,
            [],
            null,
            0,
            null,
            new DateTimeImmutable('2026-12-14T12:00:00+00:00'),
            familyName: 'Family',
        );
        $events = [];

        $sessions = $this->createMock(ExpenseReportSessionRepositoryInterface::class);
        $sessions->method('find')->willReturnCallback(static function () use (&$session): ExpenseReportSession {
            return $session;
        });
        $sessions->method('save')->willReturnCallback(static function (
            ExpenseReportSession $updated,
            int $expectedRevision,
            ?string $expectedGenerationKey,
        ) use (&$session, &$events): bool {
            self::assertSame($session->revision, $expectedRevision);
            if ($expectedGenerationKey === null) {
                self::assertNotNull($updated->generationKey);
                $events[] = 'reservation_saved';
            } else {
                self::assertSame($session->generationKey, $expectedGenerationKey);
                self::assertNotNull($updated->progressMessageId);
                $events[] = 'progress_id_saved';
            }
            $session = $updated;

            return true;
        });

        $familySettings = $this->createMock(ExpenseReportFamilySettingsProviderInterface::class);
        $familySettings->method('findForUser')->willReturn(new ExpenseReportFamilySettings(
            CurrencyCode::fromString('PLN'),
            Timezone::fromString('UTC'),
            null,
        ));
        $executions = $this->createMock(CommandExecutionStoreInterface::class);
        $executions->method('findByIdempotencyKey')->willReturn(null);
        $queue = $this->createMock(AsyncCommandQueueInterface::class);
        $queue->expects(self::once())
            ->method('enqueueReporting')
            ->willReturnCallback(static function (GenerateExpenseReportMessage $message, string $key) use (&$events): CommandExecution {
                self::assertSame([
                    'reservation_saved',
                    'progress_rendered',
                    'progress_id_saved',
                    'interaction_state_saved',
                ], $events);
                $events[] = 'queued';
                $events[] = 'worker_completed';

                return new CommandExecution(
                    CommandExecutionId::generate(),
                    $key,
                    GenerateExpenseReportMessage::TYPE,
                    $message->toPayload(),
                    CommandExecutionStatus::SUCCEEDED,
                    ['status' => 'generated'],
                    new DateTimeImmutable('2026-12-14T12:00:00+00:00'),
                    new DateTimeImmutable('2026-12-14T12:00:01+00:00'),
                    null,
                );
            });
        $clock = new MockClock('2026-12-14T12:00:00+00:00');
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $id): string => $id);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('editMessageOrReplace')
            ->willReturnCallback(static function () use (&$events): int {
                $events[] = 'progress_rendered';

                return 501;
            });
        $redis = $this->createMock(ClientInterface::class);
        $redis->expects(self::once())
            ->method('__call')
            ->willReturnCallback(static function (string $command, array $arguments) use (&$events): string {
                self::assertSame('setex', $command);
                self::assertSame('bot:interaction_state:123456', $arguments[0]);
                $events[] = 'interaction_state_saved';

                return 'OK';
            });
        $interactionStates = new UserInteractionStateRepository($redis);
        $service = new ExpenseReportSessionService(
            $sessions,
            $familySettings,
            $executions,
            new ExpenseReportAggregateSerializer(),
            $clock,
        );
        $generation = new ExpenseReportGenerationService(
            $sessions,
            $familySettings,
            $queue,
            $executions,
            new ExpenseReportAggregateSerializer(),
        );
        $screen = new ExpenseReportScreen($telegram, $translator, new ExpenseReportCallbackData());
        $requirementsFinder = new ExpenseReportRateRequirementsFinder($this->createMock(MessageBusDispatcherInterface::class));
        $periodParser = new ExpenseReportPeriodParser($clock);
        $settingsFlow = new ExpenseReportSettingsFlow(
            $telegram,
            $service,
            $periodParser,
            new ExpenseReportMonthPicker($periodParser, $screen, $interactionStates),
            $requirementsFinder,
            $screen,
            $interactionStates,
            $translator,
        );
        $flow = new ExpenseReportRateChoiceFlow(
            $service,
            $generation,
            $requirementsFinder,
            new ExpenseReportRateChoiceSelection($requirementsFinder, $service),
            $screen,
            new ExpenseReportRateChoiceScreen($telegram, $translator, new ExpenseReportCallbackData()),
            new ManualExpenseRateParser(),
            $interactionStates,
            $settingsFlow,
        );
        $context = new TelegramFamilyMemberContext(
            new TelegramUserContext($user, 'en', 123456, 123456),
            FamilySettingsView::fromFamily($family),
        );

        $flow->startGeneration($context, $session, 501);

        self::assertSame([
            'reservation_saved',
            'progress_rendered',
            'progress_id_saved',
            'interaction_state_saved',
            'queued',
            'worker_completed',
        ], $events);
    }
}
