<?php

namespace App\Tests\Unit\Currency\Application\RateResolution;

use App\Core\Application\CommandExecution\CommandExecution;
use App\Core\Application\CommandExecution\CommandExecutionStatus;
use App\Core\Application\Message\AsyncCommandQueueInterface;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Domain\ValueObject\CommandExecutionId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Currency\Application\Cache\ExchangeRateCacheLifecycle;
use App\Currency\Application\Provider\ExchangeRateProviderInterface;
use App\Currency\Application\Provider\ExchangeRateQuote;
use App\Currency\Application\RateResolution\CurrentDateExchangeRateResolutionCache;
use App\Currency\Application\RateResolution\ExchangeRateLookupRequest;
use App\Currency\Application\RateResolution\ExchangeRateResolutionService;
use App\Currency\Application\RateResolution\ExchangeRateResolutionStatus;
use App\Currency\Application\RateResolution\ExchangeRateResolver;
use App\Currency\Application\RateResolution\ResolveExchangeRateHandler;
use App\Currency\Application\RateResolution\ResolveExchangeRateMessage;
use App\Currency\Domain\Entity\ExchangeRate;
use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use App\Currency\Domain\ValueObject\ExchangeRateValue;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\FamilyRepositoryInterface;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExchangeRateResolutionServiceTest extends TestCase
{
    public function testRateResolutionMessageUsesStableCommandType(): void
    {
        $message = $this->message($this->familyId(), $this->userId());

        self::assertSame('rates.resolve', $message->getCommandType());
    }

    public function testRateResolutionHandlerMatchesStableCommandType(): void
    {
        $handler = new ResolveExchangeRateHandler(
            $this->createMock(FamilyRepositoryInterface::class),
            $this->createMock(FamilyMemberRepositoryInterface::class),
            $this->resolver($this->createMock(ExchangeRateProviderInterface::class)),
        );

        self::assertTrue($handler->supports(ResolveExchangeRateMessage::TYPE));
        self::assertFalse($handler->supports(ResolveExchangeRateMessage::class));
    }

    public function testQueuesCacheMissThroughInteractiveOutboxWithSettingsSnapshot(): void
    {
        $familyId = $this->familyId();
        $userId = $this->userId();
        $families = $this->createMock(FamilyRepositoryInterface::class);
        $families->expects(self::once())->method('findById')->with($familyId)->willReturn($this->family($familyId));
        $members = $this->createMock(FamilyMemberRepositoryInterface::class);
        $members->expects(self::once())->method('isMember')->with($familyId, $userId)->willReturn(true);
        $provider = $this->createMock(ExchangeRateProviderInterface::class);
        $provider->expects(self::never())->method('fetchRate');
        $queue = $this->createMock(AsyncCommandQueueInterface::class);
        $queue->expects(self::once())
            ->method('enqueueInteractive')
            ->with(
                self::callback(static function (ResolveExchangeRateMessage $message) use ($familyId, $userId): bool {
                    self::assertSame((string) $familyId, (string) $message->familyId);
                    self::assertSame((string) $userId, (string) $message->requestedByUserId);
                    self::assertSame('NBP', $message->requestedProvider);
                    self::assertSame('Europe/Warsaw', (string) $message->familyTimezone);

                    return true;
                }),
                'lookup-key-1',
            )
            ->willReturn($this->pendingExecution('lookup-key-1'));
        $service = new ExchangeRateResolutionService(
            $families,
            $members,
            $this->resolver($provider),
            $queue,
        );

        $result = $service->request($this->request($familyId, $userId));

        self::assertSame(ExchangeRateResolutionStatus::QUEUED, $result->status);
        self::assertSame(CommandExecutionStatus::PENDING, $result->execution?->status);
    }

    public function testRejectsRateRequestFromNonMemberBeforeQueueing(): void
    {
        $familyId = $this->familyId();
        $userId = $this->userId();
        $families = $this->createMock(FamilyRepositoryInterface::class);
        $families->expects(self::never())->method('findById');
        $members = $this->createMock(FamilyMemberRepositoryInterface::class);
        $members->expects(self::once())->method('isMember')->with($familyId, $userId)->willReturn(false);
        $queue = $this->createMock(AsyncCommandQueueInterface::class);
        $queue->expects(self::never())->method('enqueueInteractive');
        $service = new ExchangeRateResolutionService(
            $families,
            $members,
            $this->resolver($this->createMock(ExchangeRateProviderInterface::class)),
            $queue,
        );

        $this->expectException(NotFamilyMemberException::class);
        $service->request($this->request($familyId, $userId));
    }

    #[DataProvider('reportingCurrencyCacheStates')]
    public function testRejectsRateRequestForOutdatedReportingCurrencyBeforeResolving(bool $hasCachedRate): void
    {
        $familyId = $this->familyId();
        $userId = $this->userId();
        $families = $this->createMock(FamilyRepositoryInterface::class);
        $families->expects(self::once())
            ->method('findById')
            ->with($familyId)
            ->willReturn($this->family($familyId, reportingCurrency: 'EUR'));
        $members = $this->createMock(FamilyMemberRepositoryInterface::class);
        $members->expects(self::once())->method('isMember')->with($familyId, $userId)->willReturn(true);
        $provider = $this->createMock(ExchangeRateProviderInterface::class);
        $provider->expects(self::never())->method('fetchRate');
        $queue = $this->createMock(AsyncCommandQueueInterface::class);
        $queue->expects(self::never())->method('enqueueInteractive');
        $exchangeRates = new InMemoryExchangeRateRepository();
        if ($hasCachedRate) {
            $exchangeRates->save(ExchangeRate::create(
                CurrencyCode::fromString('EUR'),
                CurrencyCode::fromString('USD'),
                ExchangeRateValue::fromString('4.30'),
                new DateTimeImmutable('2026-12-07'),
                new DateTimeImmutable('2026-12-07'),
                null,
                'nbp',
                'NBP',
                new DateTimeImmutable('2026-12-07T12:00:00+00:00'),
            ));
        }
        $service = new ExchangeRateResolutionService(
            $families,
            $members,
            $this->resolver($provider, $exchangeRates),
            $queue,
        );

        $result = $service->request($this->request($familyId, $userId));

        self::assertSame(ExchangeRateResolutionStatus::SETTINGS_CHANGED, $result->status);
        self::assertNull($result->rate);
    }

    /** @return iterable<string, array{bool}> */
    public static function reportingCurrencyCacheStates(): iterable
    {
        yield 'cache miss' => [false];
        yield 'cache hit' => [true];
    }

    #[DataProvider('changedFamilySettings')]
    public function testWorkerRejectsResultWhenRateSettingsChanged(
        string $provider,
        string $reportingCurrency,
    ): void {
        $familyId = $this->familyId();
        $userId = $this->userId();
        $message = $this->message($familyId, $userId);
        $families = $this->createMock(FamilyRepositoryInterface::class);
        $families->expects(self::exactly(2))
            ->method('findById')
            ->with($familyId)
            ->willReturn($this->family($familyId, $provider, $reportingCurrency));
        $members = $this->createMock(FamilyMemberRepositoryInterface::class);
        $members->expects(self::exactly(2))->method('isMember')->with($familyId, $userId)->willReturn(true);
        $provider = $this->createMock(ExchangeRateProviderInterface::class);
        $provider->expects(self::never())->method('fetchRate');
        $handler = new ResolveExchangeRateHandler($families, $members, $this->resolver($provider));

        $prepared = $handler->prepare($message->toPayload(), 'lookup-key-1');
        $outcome = $handler->commit($prepared, 'lookup-key-1');

        self::assertSame(ExchangeRateResolutionStatus::SETTINGS_CHANGED->value, $outcome['status']);
        self::assertNull($outcome['rate']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function changedFamilySettings(): iterable
    {
        yield 'provider changed' => ['ECB', 'USD'];
        yield 'reporting currency changed' => ['NBP', 'EUR'];
    }

    public function testWorkerRechecksMembershipBeforeReturningFetchedRate(): void
    {
        $familyId = $this->familyId();
        $userId = $this->userId();
        $message = $this->message($familyId, $userId);
        $family = $this->family($familyId);
        $families = $this->createMock(FamilyRepositoryInterface::class);
        $families->expects(self::once())->method('findById')->with($familyId)->willReturn($family);
        $members = $this->createMock(FamilyMemberRepositoryInterface::class);
        $members->expects(self::exactly(2))->method('isMember')->with($familyId, $userId)->willReturnOnConsecutiveCalls(true, false);
        $provider = $this->createMock(ExchangeRateProviderInterface::class);
        $provider->expects(self::once())
            ->method('fetchRate')
            ->willReturn(new ExchangeRateQuote(
                CurrencyCode::fromString('EUR'),
                CurrencyCode::fromString('USD'),
                ExchangeRateValue::fromString('4.30'),
                new DateTimeImmutable('2026-12-07'),
                'NBP',
            ));
        $handler = new ResolveExchangeRateHandler($families, $members, $this->resolver($provider));

        $prepared = $handler->prepare($message->toPayload(), 'lookup-key-1');
        $outcome = $handler->commit($prepared, 'lookup-key-1');

        self::assertSame(ExchangeRateResolutionStatus::ACCESS_REVOKED->value, $outcome['status']);
        self::assertNull($outcome['rate']);
    }

    private function resolver(
        ExchangeRateProviderInterface $provider,
        ?InMemoryExchangeRateRepository $exchangeRates = null,
    ): ExchangeRateResolver {
        $cacheLifecycle = new ExchangeRateCacheLifecycle(
            $exchangeRates ?? new InMemoryExchangeRateRepository(),
            new InMemoryExchangeRateLookupMissRepository(),
            new InMemoryCurrentDateRateCache(),
            3600,
            86400,
            604800,
            86400,
        );

        return new ExchangeRateResolver(
            $cacheLifecycle,
            new CurrentDateExchangeRateResolutionCache($cacheLifecycle),
            $provider,
            new FixedClock(new DateTimeImmutable('2026-12-08T10:00:00+00:00')),
        );
    }

    private function request(FamilyId $familyId, UserId $userId): ExchangeRateLookupRequest
    {
        return new ExchangeRateLookupRequest(
            $familyId,
            $userId,
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            new DateTimeImmutable('2026-12-07'),
            'lookup-key-1',
        );
    }

    private function message(FamilyId $familyId, UserId $userId): ResolveExchangeRateMessage
    {
        return new ResolveExchangeRateMessage(
            $familyId,
            $userId,
            CurrencyCode::fromString('EUR'),
            CurrencyCode::fromString('USD'),
            new DateTimeImmutable('2026-12-07'),
            'NBP',
            Timezone::fromString('Europe/Warsaw'),
        );
    }

    private function family(
        FamilyId $familyId,
        string $provider = 'NBP',
        string $reportingCurrency = 'USD',
    ): Family {
        return Family::create(
            name: 'Test family',
            timezone: Timezone::fromString('Europe/Warsaw'),
            defaultExpenseCurrency: CurrencyCode::fromString('PLN'),
            reportingCurrency: CurrencyCode::fromString($reportingCurrency),
            defaultExchangeRateProvider: ExchangeRateProvider::fromString($provider),
            id: $familyId,
        );
    }

    private function pendingExecution(string $idempotencyKey): CommandExecution
    {
        return new CommandExecution(
            id: CommandExecutionId::fromString('01a1ad3d-d634-7263-ac8a-09c90c4c3706'),
            idempotencyKey: $idempotencyKey,
            commandType: ResolveExchangeRateMessage::TYPE,
            requestPayload: [],
            status: CommandExecutionStatus::PENDING,
            outcomePayload: null,
            createdAt: new DateTimeImmutable('2026-12-08T10:00:00+00:00'),
            completedAt: null,
            deliveredAt: null,
        );
    }

    private function familyId(): FamilyId
    {
        return FamilyId::fromString('01a1ad3d-d634-7263-ac8a-09c90c4c3704');
    }

    private function userId(): UserId
    {
        return UserId::fromString('01a1ad3d-d634-7263-ac8a-09c90c4c3705');
    }
}
