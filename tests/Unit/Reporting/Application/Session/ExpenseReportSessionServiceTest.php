<?php

namespace App\Tests\Unit\Reporting\Application\Session;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Application\Message\AsyncCommandQueueInterface;
use App\Core\Domain\ValueObject\CommandExecutionId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExchangeRateValue;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Message\GenerateExpenseReportMessage;
use App\Reporting\Application\Session\ExpenseReportAggregateSerializer;
use App\Reporting\Application\Session\ExpenseReportGenerationService;
use App\Reporting\Application\Session\ExpenseReportGenerationOutcome;
use App\Reporting\Application\Session\ExpenseReportGenerationStage;
use App\Reporting\Application\Session\ExpenseReportGenerationStatus;
use App\Reporting\Application\Session\ExpenseReportRateChoice;
use App\Reporting\Application\Session\ExpenseReportSession;
use App\Reporting\Application\Session\ExpenseReportSessionConflictException;
use App\Reporting\Application\Session\ExpenseReportSessionRepositoryInterface;
use App\Reporting\Application\Session\ExpenseReportSessionService;
use App\Reporting\Application\Settings\ExpenseReportFamilySettings;
use App\Reporting\Application\Settings\ExpenseReportFamilySettingsProviderInterface;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class ExpenseReportSessionServiceTest extends TestCase
{
    private ExpenseReportSessionRepositoryInterface&MockObject $sessions;
    private ExpenseReportFamilySettingsProviderInterface&MockObject $familySettings;
    private AsyncCommandQueueInterface&MockObject $queue;
    private CommandExecutionStoreInterface&MockObject $executions;
    private MockClock $clock;
    private ExpenseReportSessionService $service;
    private ExpenseReportGenerationService $generation;
    private FamilyId $familyId;
    private UserId $userId;
    private CurrencyCode $eur;
    private CurrencyCode $pln;

    #[\Override]
    protected function setUp(): void
    {
        $this->sessions = $this->createMock(ExpenseReportSessionRepositoryInterface::class);
        $this->familySettings = $this->createMock(ExpenseReportFamilySettingsProviderInterface::class);
        $this->queue = $this->createMock(AsyncCommandQueueInterface::class);
        $this->executions = $this->createMock(CommandExecutionStoreInterface::class);
        $this->clock = new MockClock('2026-12-13T12:00:00+00:00');
        $this->familyId = FamilyId::fromString(Uuid::v7()->toRfc4122());
        $this->userId = UserId::fromString(Uuid::v7()->toRfc4122());
        $this->eur = CurrencyCode::fromString('EUR');
        $this->pln = CurrencyCode::fromString('PLN');
        $this->familySettings->method('findForUser')->willReturn(
            new ExpenseReportFamilySettings($this->pln, Timezone::fromString('UTC'), 'ECB'),
        );
        $this->service = new ExpenseReportSessionService(
            $this->sessions,
            $this->familySettings,
            $this->executions,
            new ExpenseReportAggregateSerializer(),
            $this->clock,
        );
        $this->generation = new ExpenseReportGenerationService(
            $this->sessions,
            $this->familySettings,
            $this->queue,
            $this->executions,
            new ExpenseReportAggregateSerializer(),
        );
    }

    public function testCreatesAuthorizedSessionWithTwentyFourHourExpiry(): void
    {
        $this->sessions->expects(self::once())
            ->method('create')
            ->with(self::callback(
                static fn(ExpenseReportSession $session): bool
                => $session->reportingCurrency->equals(CurrencyCode::fromString('PLN'))
                && $session->expiresAt->getTimestamp() - $session->periodStart->setTime(12, 0)->getTimestamp() > 0,
            ));

        $session = $this->service->create(
            $this->familyId,
            $this->userId,
            123456,
            new DateTimeImmutable('2026-12-01', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-12-31', new DateTimeZone('UTC')),
            ReportTimeGrouping::MONTH,
        );

        self::assertSame('PLN', (string) $session->reportingCurrency);
        self::assertSame(24 * 60 * 60, $session->expiresAt->getTimestamp() - $this->clock->now()->getTimestamp());
    }

    public function testGenerationReservationIsPersistedBeforeQueueingAndPendingExecutionIsReused(): void
    {
        $session = $this->session();
        $events = [];
        /** @var array<string, CommandExecution> $executionByKey */
        $executionByKey = [];
        $this->sessions->method('find')->willReturnCallback(static function () use (&$session): ExpenseReportSession {
            return $session;
        });
        $this->sessions->method('save')->willReturnCallback(static function (ExpenseReportSession $updated) use (&$session, &$events): bool {
            $session = $updated;
            $events[] = 'reserved';

            return true;
        });
        $this->executions->method('findByIdempotencyKey')->willReturnCallback(
            static function (string $key) use (&$executionByKey): ?CommandExecution {
                return $executionByKey[$key] ?? null;
            },
        );
        $this->queue->expects(self::once())
            ->method('enqueueReporting')
            ->willReturnCallback(function (GenerateExpenseReportMessage $message, string $key) use (&$executionByKey, &$events): CommandExecution {
                self::assertSame(['reserved'], $events);
                $events[] = 'enqueued';
                $execution = $this->execution($key, $message, CommandExecutionStatus::PENDING);
                $executionByKey[$key] = $execution;

                return $execution;
            });

        $reservation = $this->generation->reserveGeneration($session->id, $this->familyId, $this->userId, $session->privateChatId);
        self::assertTrue($reservation->requiresEnqueue);
        self::assertTrue($reservation->shouldShowProgress);
        self::assertNotNull($reservation->session->generationKey);
        self::assertSame(['reserved'], $events);

        $first = $this->generation->enqueueReservedGeneration($reservation->session);
        $secondReservation = $this->generation->reserveGeneration($session->id, $this->familyId, $this->userId, $session->privateChatId);

        self::assertFalse($secondReservation->requiresEnqueue);
        self::assertTrue($secondReservation->shouldShowProgress);
        self::assertSame($first->idempotencyKey, $secondReservation->session->generationKey);
        self::assertSame(CommandExecutionStatus::PENDING, $first->status);
        self::assertSame(['reserved', 'enqueued'], $events);
    }

    public function testMissingExecutionReusesExistingReservationAndIdempotencyKey(): void
    {
        $session = $this->session([], 'report:reserved', 2);
        $this->sessions->method('find')->willReturn($session);
        $this->executions->expects(self::exactly(2))
            ->method('findByIdempotencyKey')
            ->with('report:reserved')
            ->willReturn(null);
        $this->queue->expects(self::once())
            ->method('enqueueReporting')
            ->with(
                self::callback(static function (GenerateExpenseReportMessage $message) use ($session): bool {
                    return $message->sessionId === $session->id;
                }),
                'report:reserved',
            )
            ->willReturnCallback(fn(GenerateExpenseReportMessage $message, string $key): CommandExecution => $this->execution(
                $key,
                $message,
                CommandExecutionStatus::PENDING,
            ));

        $reservation = $this->generation->reserveGeneration($session->id, $this->familyId, $this->userId, $session->privateChatId);
        $execution = $this->generation->enqueueReservedGeneration($reservation->session);

        self::assertTrue($reservation->requiresEnqueue);
        self::assertSame('report:reserved', $reservation->session->generationKey);
        self::assertSame('report:reserved', $execution->idempotencyKey);
    }

    public function testReportSettingsChangePreservesManualRateChoicesAndInvalidatesResult(): void
    {
        $session = $this->session([
            ExpenseReportRateChoice::manual($this->eur, $this->pln, ExchangeRateValue::fromString('4.0')),
        ], 'report:old');
        $this->sessions->method('find')->willReturn($session);
        $this->sessions->expects(self::once())->method('save')->willReturnCallback(
            static function (ExpenseReportSession $updated, int $revision, ?string $generationKey) use ($session): bool {
                self::assertSame($session->revision, $revision);
                self::assertSame('report:old', $generationKey);
                self::assertNull($updated->generationKey);
                self::assertNull($updated->result);
                self::assertSame('4.0', (string) $updated->rateChoices[0]->manualRate);

                return true;
            },
        );

        $updated = $this->service->updateSettings(
            $session->id,
            $this->familyId,
            $this->userId,
            $session->privateChatId,
            $session->revision,
            new DateTimeImmutable('2026-11-01', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-11-30', new DateTimeZone('UTC')),
            ReportTimeGrouping::WEEK,
            true,
            false,
        );

        self::assertSame($session->revision + 1, $updated->revision);
        self::assertSame(1, count($updated->rateChoices));
    }

    public function testRetryAfterFailedExecutionCreatesNewAttemptKey(): void
    {
        $session = $this->session([], 'report:previous', 0);
        $this->sessions->method('find')->willReturnCallback(static function () use (&$session): ExpenseReportSession {
            return $session;
        });
        $this->sessions->method('save')->willReturnCallback(static function (ExpenseReportSession $updated) use (&$session): bool {
            $session = $updated;

            return true;
        });
        $failed = $this->execution('report:previous', new GenerateExpenseReportMessage(
            $session->id,
            $this->familyId,
            $this->userId,
            $session->privateChatId,
            $session->revision,
        ), CommandExecutionStatus::FAILED);
        $this->executions->method('findByIdempotencyKey')->willReturnCallback(
            static fn(string $key): ?CommandExecution => $key === 'report:previous' ? $failed : null,
        );
        $this->queue->expects(self::once())
            ->method('enqueueReporting')
            ->willReturnCallback(function (GenerateExpenseReportMessage $message, string $key) use (&$session): CommandExecution {
                self::assertSame(1, $session->generationAttempt);
                self::assertNotSame('report:previous', $key);

                return $this->execution($key, $message, CommandExecutionStatus::PENDING);
            });

        $reservation = $this->generation->reserveGeneration(
            $session->id,
            $this->familyId,
            $this->userId,
            $session->privateChatId,
            retry: true,
        );
        $execution = $this->generation->enqueueReservedGeneration($reservation->session);

        self::assertTrue($reservation->requiresEnqueue);
        self::assertSame(CommandExecutionStatus::PENDING, $execution->status);
        self::assertSame(1, $session->generationAttempt);
        self::assertNotSame('report:previous', $reservation->session->generationKey);
    }

    public function testChangedFamilyProviderRetriesUnavailableReportAndPreservesManualChoices(): void
    {
        $manualChoice = ExpenseReportRateChoice::manual($this->eur, $this->pln, ExchangeRateValue::fromString('4.0'));
        $session = $this->session([$manualChoice], 'report:previous', 0);
        $this->sessions->method('find')->willReturnCallback(static function () use (&$session): ExpenseReportSession {
            return $session;
        });
        $this->sessions->method('save')->willReturnCallback(static function (ExpenseReportSession $updated) use (&$session): bool {
            $session = $updated;

            return true;
        });
        $unavailable = (new ExpenseReportGenerationOutcome(
            ExpenseReportGenerationStatus::RATE_UNAVAILABLE,
            providerId: 'NBP',
            timezone: 'UTC',
        ))->toPayload(new ExpenseReportAggregateSerializer());
        $previousExecution = $this->execution(
            'report:previous',
            new GenerateExpenseReportMessage(
                $session->id,
                $this->familyId,
                $this->userId,
                $session->privateChatId,
                $session->revision,
            ),
            CommandExecutionStatus::SUCCEEDED,
            $unavailable,
        );
        $this->executions->method('findByIdempotencyKey')->willReturnCallback(
            static function (string $key) use ($previousExecution): ?CommandExecution {
                return $key === 'report:previous' ? $previousExecution : null;
            },
        );
        $this->queue->expects(self::once())
            ->method('enqueueReporting')
            ->willReturnCallback(function (GenerateExpenseReportMessage $message, string $key): CommandExecution {
                self::assertNotSame('report:previous', $key);

                return $this->execution($key, $message, CommandExecutionStatus::PENDING);
            });

        $reservation = $this->generation->reserveGeneration($session->id, $this->familyId, $this->userId, $session->privateChatId);
        $execution = $this->generation->enqueueReservedGeneration($reservation->session);

        self::assertTrue($reservation->requiresEnqueue);
        self::assertSame(CommandExecutionStatus::PENDING, $execution->status);
        self::assertSame(1, $session->generationAttempt);
        self::assertSame($manualChoice, $session->rateChoices[0]);
    }

    public function testRejectsStaleSessionRevisionBeforeUpdating(): void
    {
        $session = $this->session();
        $this->sessions->method('find')->willReturn($session);
        $this->sessions->expects(self::never())->method('save');

        $this->expectException(ExpenseReportSessionConflictException::class);

        $this->service->updateSettings(
            $session->id,
            $this->familyId,
            $this->userId,
            $session->privateChatId,
            99,
            new DateTimeImmutable('2026-12-01', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-12-31', new DateTimeZone('UTC')),
            ReportTimeGrouping::DAY,
            false,
            false,
        );
    }

    public function testMarksCurrentGenerationAsGeneratingWithoutChangingRevision(): void
    {
        $session = $this->session([], 'report:current');
        $this->sessions->method('find')->willReturnCallback(static function () use (&$session): ExpenseReportSession {
            return $session;
        });
        $this->sessions->expects(self::once())
            ->method('save')
            ->with(
                self::callback(static fn(ExpenseReportSession $updated): bool => $updated->generationStage === ExpenseReportGenerationStage::GENERATING),
                0,
                'report:current',
            )
            ->willReturnCallback(static function (ExpenseReportSession $updated) use (&$session): bool {
                $session = $updated;

                return true;
            });

        $updated = $this->service->markGenerationStarted($session);

        self::assertNotNull($updated);
        self::assertSame(0, $updated->revision);
        self::assertSame('report:current', $updated->generationKey);
        self::assertSame(ExpenseReportGenerationStage::GENERATING, $updated->generationStage);
    }


    /** @param list<ExpenseReportRateChoice> $choices */
    private function session(array $choices = [], ?string $generationKey = null, int $attempt = 0): ExpenseReportSession
    {
        return new ExpenseReportSession(
            Uuid::v7()->toRfc4122(),
            $this->familyId,
            $this->userId,
            123456,
            $this->pln,
            new DateTimeImmutable('2026-12-01', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-12-31', new DateTimeZone('UTC')),
            ReportTimeGrouping::ENTIRE_PERIOD,
            false,
            false,
            0,
            $choices,
            $generationKey,
            $attempt,
            null,
            $this->clock->now()->modify('+24 hours'),
        );
    }

    /** @param array<string, mixed>|null $outcomePayload */
    private function execution(
        string $key,
        GenerateExpenseReportMessage $message,
        CommandExecutionStatus $status,
        ?array $outcomePayload = null,
    ): CommandExecution {
        $completedAt = $status === CommandExecutionStatus::PENDING ? null : $this->clock->now();

        return new CommandExecution(
            CommandExecutionId::generate(),
            $key,
            GenerateExpenseReportMessage::TYPE,
            $message->toPayload(),
            $status,
            $outcomePayload,
            $this->clock->now(),
            $completedAt,
            null,
        );
    }
}
