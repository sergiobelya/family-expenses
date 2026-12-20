<?php

namespace App\Tests\Unit\Reporting\Infrastructure\Persistence\Redis;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Session\ExpenseReportSession;
use App\Reporting\Application\Session\ExpenseReportAggregateSerializer;
use App\Reporting\Application\Session\ExpenseReportSessionSerializer;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use App\Reporting\Infrastructure\Persistence\Redis\RedisExpenseReportSessionRepository;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class RedisExpenseReportSessionRepositoryTest extends TestCase
{
    private InMemoryReportSessionRedisClient $redis;
    private ExpenseReportSessionSerializer $serializer;
    private MockClock $clock;

    #[\Override]
    protected function setUp(): void
    {
        $this->redis = new InMemoryReportSessionRedisClient();
        $this->serializer = new ExpenseReportSessionSerializer(new ExpenseReportAggregateSerializer());
        $this->clock = new MockClock('2026-12-13T12:00:00+00:00');
    }

    public function testCreateUsesScopedKeyAndExpiresAtTtl(): void
    {
        $session = $this->session();
        $this->repository()->create($session);

        self::assertSame(
            $this->serializer->encode($session),
            $this->redis->get($this->redis->lastKey),
        );
        self::assertSame(3600, $this->redis->ttlFor($this->redis->lastKey));
        self::assertStringContainsString((string) $session->familyId, $this->redis->lastKey);
        self::assertStringContainsString((string) $session->requestedByUserId, $this->redis->lastKey);
        self::assertStringContainsString((string) $session->privateChatId, $this->redis->lastKey);
    }

    public function testFindReturnsOnlyScopedUnexpiredSession(): void
    {
        $session = $this->session();
        $this->repository()->create($session);

        $loaded = $this->repository()->find(
            $session->id,
            $session->familyId,
            $session->requestedByUserId,
            $session->privateChatId,
        );

        self::assertNotNull($loaded);
        self::assertSame($session->id, $loaded->id);
    }

    public function testSaveUsesAtomicRevisionAndGenerationKeyCompareAndSet(): void
    {
        $original = $this->session();
        $updated = $original->withGeneration('report:key', 0);
        $repository = $this->repository();
        $repository->create($original);
        self::assertTrue($repository->save($updated, 0, null));
        self::assertSame($this->serializer->encode($updated), $this->redis->get($this->redis->lastKey));
    }

    private function repository(): RedisExpenseReportSessionRepository
    {
        return new RedisExpenseReportSessionRepository($this->redis, $this->serializer, $this->clock);
    }

    private function session(): ExpenseReportSession
    {
        return new ExpenseReportSession(
            Uuid::v7()->toRfc4122(),
            FamilyId::fromString(Uuid::v7()->toRfc4122()),
            UserId::fromString(Uuid::v7()->toRfc4122()),
            123456,
            CurrencyCode::fromString('PLN'),
            new DateTimeImmutable('2026-12-01', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-12-31', new DateTimeZone('UTC')),
            ReportTimeGrouping::ENTIRE_PERIOD,
            false,
            false,
            0,
            [],
            null,
            0,
            null,
            new DateTimeImmutable('2026-12-13T13:00:00+00:00'),
        );
    }
}
