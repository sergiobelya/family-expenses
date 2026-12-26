<?php

namespace App\Tests\Unit\Expense\Infrastructure\Persistence\Redis;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\Draft\ExpenseDraft;
use App\Expense\Application\Draft\ExpenseDraftConcurrencyException;
use App\Expense\Application\Draft\ExpenseDraftStatus;
use App\Expense\Infrastructure\Persistence\Redis\ExpenseDraftRepository;
use App\Expense\Infrastructure\Persistence\Redis\ExpenseDraftSerializer;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftInteractionState;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftStep;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Predis\Command\CommandInterface;
use Predis\Command\FactoryInterface;
use Predis\ClientInterface;
use Predis\Configuration\OptionsInterface;
use Predis\Connection\ConnectionInterface;

#[CoversClass(ExpenseDraftRepository::class)]
final class ExpenseDraftRepositoryTest extends TestCase
{
    public function testDraftAndInteractionShareScopedRedisKeyAndTwentyFourHourTtl(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $key = 'expense:draft:' . $userId->toRfc4122() . ':' . $familyId->toRfc4122();
        $draft = ExpenseDraft::createNew($userId, $familyId, new DateTimeImmutable());
        $interaction = ExpenseDraftInteractionState::createNew(123, 456, ExpenseDraftStep::STORE);
        $redis = new RecordingPredisClient();

        $repository = new ExpenseDraftRepository($redis, new ExpenseDraftSerializer());
        $repository->save($draft);
        $repository->saveInteractionState($draft, $interaction);
        $storedPayload = $redis->values[$key];
        $repository->remove($userId, $familyId);

        $payload = json_decode($storedPayload, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['get', 'eval', 'get', 'get', 'eval', 'del'], array_column($redis->commands, 0));
        self::assertSame($key, $redis->commands[1][3]);
        self::assertGreaterThanOrEqual(86399, $redis->commands[1][6]);
        self::assertLessThanOrEqual(86400, $redis->commands[1][6]);
        self::assertNull(json_decode($redis->commands[1][7], true, flags: JSON_THROW_ON_ERROR)['interaction']);
        self::assertSame($key, $redis->commands[4][3]);
        self::assertGreaterThanOrEqual(86399, $redis->commands[4][6]);
        self::assertLessThanOrEqual(86400, $redis->commands[4][6]);
        self::assertSame($userId->toRfc4122(), $payload['draft']['user_id']);
        self::assertSame($familyId->toRfc4122(), $payload['draft']['family_id']);
        self::assertSame(2, $payload['draft_revision']);
        self::assertSame(1, $payload['interaction_revision']);
        self::assertSame(123, $payload['interaction']['telegram_user_id']);
        self::assertSame('store', $payload['interaction']['current_step']);
        self::assertSame($payload['draft']['updated_at'], $payload['interaction']['draft_updated_at']);
    }

    public function testDurableDraftsDoNotExpireBeforeSaveAttemptResolution(): void
    {
        $redis = new RecordingPredisClient();
        $repository = new ExpenseDraftRepository($redis, new ExpenseDraftSerializer());

        foreach ([ExpenseDraftStatus::SAVING, ExpenseDraftStatus::SAVE_UNKNOWN] as $status) {
            $userId = UserId::generate();
            $familyId = FamilyId::generate();
            $key = 'expense:draft:' . $userId->toRfc4122() . ':' . $familyId->toRfc4122();
            $draft = ExpenseDraft::createNew($userId, $familyId, new DateTimeImmutable());
            $draft->setStatus($status);

            $repository->save($draft);

            self::assertArrayHasKey($key, $redis->values);
            self::assertNull($redis->ttls[$key]);
        }

        self::assertStringContainsString(
            "redis.call('SET', KEYS[1], ARGV[4])",
            (string) $redis->commands[1][1],
        );
    }

    public function testInteractionActivityKeepsDraftRevisionSynchronizedForNextSave(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $repository = new ExpenseDraftRepository(new RecordingPredisClient(), new ExpenseDraftSerializer());
        $draft = ExpenseDraft::createNew($userId, $familyId, new DateTimeImmutable());
        $repository->save($draft);
        $interaction = ExpenseDraftInteractionState::createNew(123, 456, ExpenseDraftStep::STORE);

        $repository->saveInteractionState($draft, $interaction);
        $repository->save($draft);

        self::assertSame($repository->find($userId, $familyId)?->persistenceRevision, $draft->persistenceRevision);
    }

    public function testPendingCreatedStoreSelectionRoundTripsWithInteractionState(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $repository = new ExpenseDraftRepository(new RecordingPredisClient(), new ExpenseDraftSerializer());
        $draft = ExpenseDraft::createNew($userId, $familyId, new DateTimeImmutable());
        $repository->save($draft);
        $interaction = ExpenseDraftInteractionState::createNew(123, 456, ExpenseDraftStep::STORE);
        $storeId = StoreId::generate();
        $categoryId = CategoryId::generate();
        $interaction->setPendingCreatedStore($storeId, $categoryId);

        $repository->saveInteractionState($draft, $interaction);
        $restored = $repository->findInteractionState($userId, $familyId);

        self::assertNotNull($restored);
        self::assertEquals($storeId, $restored->pendingCreatedStoreId);
        self::assertEquals($categoryId, $restored->pendingCreatedStoreDefaultCategoryId);
    }

    public function testConcurrentDraftAndInteractionWritesRejectStaleRevisions(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $repository = new ExpenseDraftRepository(new RecordingPredisClient(), new ExpenseDraftSerializer());
        $draft = ExpenseDraft::createNew($userId, $familyId, new DateTimeImmutable());
        $repository->save($draft);
        $firstDraft = $repository->find($userId, $familyId);
        $staleDraft = $repository->find($userId, $familyId);
        self::assertNotNull($firstDraft);
        self::assertNotNull($staleDraft);
        $firstDraft->setAmount('12.00', 'PLN');
        $repository->save($firstDraft);
        $staleDraft->setCurrency('PLN');

        try {
            $repository->save($staleDraft);
            self::fail('A stale draft revision should be rejected.');
        } catch (ExpenseDraftConcurrencyException) {
        }

        $interaction = ExpenseDraftInteractionState::createNew(123, 456, ExpenseDraftStep::STORE);
        $interactionDraft = $repository->find($userId, $familyId);
        self::assertNotNull($interactionDraft);
        $repository->saveInteractionState($interactionDraft, $interaction);
        $firstState = $repository->findInteractionState($userId, $familyId);
        $staleState = $repository->findInteractionState($userId, $familyId);
        self::assertNotNull($firstState);
        self::assertNotNull($staleState);
        $firstState->setStep(ExpenseDraftStep::AMOUNT);
        $repository->saveInteractionState($interactionDraft, $firstState);
        $staleState->setStep(ExpenseDraftStep::CATEGORY);
        $currentDraft = $repository->find($userId, $familyId);
        self::assertNotNull($currentDraft);

        $this->expectException(ExpenseDraftConcurrencyException::class);
        $repository->saveInteractionState($currentDraft, $staleState);
    }

    public function testCardReanchorDoesNotExtendTheInactivityExpiry(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $repository = new ExpenseDraftRepository(new RecordingPredisClient(), new ExpenseDraftSerializer());
        $draft = ExpenseDraft::createNew($userId, $familyId, new DateTimeImmutable());
        $repository->save($draft);
        $state = ExpenseDraftInteractionState::createNew(123, 456, ExpenseDraftStep::STORE);
        $repository->saveInteractionState($draft, $state);
        $storedDraft = $repository->find($userId, $familyId);
        $storedState = $repository->findInteractionState($userId, $familyId);
        self::assertNotNull($storedDraft);
        self::assertNotNull($storedState);
        $expiry = $storedDraft->expiresAt;
        $storedState->setCardMessage(789);

        $repository->saveInteractionState($storedDraft, $storedState);

        self::assertEquals($expiry, $repository->find($userId, $familyId)?->expiresAt);
    }

    public function testConditionalRemoveDoesNotDeleteARefreshedDraft(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $repository = new ExpenseDraftRepository(new RecordingPredisClient(), new ExpenseDraftSerializer());
        $draft = ExpenseDraft::createNew($userId, $familyId, new DateTimeImmutable());
        $repository->save($draft);
        $staleDraft = $repository->find($userId, $familyId);
        $currentDraft = $repository->find($userId, $familyId);
        self::assertNotNull($staleDraft);
        self::assertNotNull($currentDraft);
        $currentDraft->setAmount('12.00', 'PLN');
        $repository->save($currentDraft);

        try {
            $repository->remove($userId, $familyId, $staleDraft->persistenceRevision);
            self::fail('A stale revision must not delete the refreshed draft.');
        } catch (ExpenseDraftConcurrencyException) {
        }

        self::assertSame('12.00', $repository->find($userId, $familyId)?->amount);
    }
    public function testLegacyFlatPayloadCanBeSavedWithOptimisticRevisions(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $key = 'expense:draft:' . $userId->toRfc4122() . ':' . $familyId->toRfc4122();
        $now = new DateTimeImmutable();
        $redis = new RecordingPredisClient();
        $redis->values[$key] = json_encode([
            'status' => 'active',
            'user_id' => $userId->toRfc4122(),
            'family_id' => $familyId->toRfc4122(),
            'telegram_user_id' => 123,
            'chat_id' => 456,
            'current_step' => 'store',
            'card_message_id' => 789,
            'card_revision' => 0,
            'category_allocations' => [],
            'idempotency_key' => 'legacy-key',
            'created_at' => $now->format(DateTimeImmutable::RFC3339),
            'updated_at' => $now->format(DateTimeImmutable::RFC3339),
            'expires_at' => $now->modify('+1 day')->format(DateTimeImmutable::RFC3339),
        ], JSON_THROW_ON_ERROR);
        $repository = new ExpenseDraftRepository($redis, new ExpenseDraftSerializer());
        $draft = $repository->find($userId, $familyId);
        self::assertNotNull($draft);
        self::assertSame(0, $draft->persistenceRevision);
        $draft->setAmount('12.00', 'PLN');
        $repository->save($draft);
        self::assertSame(1, $draft->persistenceRevision);
        self::assertSame(1, json_decode($redis->values[$key], true, flags: JSON_THROW_ON_ERROR)['draft_revision']);
        self::assertSame(ExpenseDraftStep::STORE, $repository->findInteractionState($userId, $familyId)?->currentStep);
    }
}

final class RecordingPredisClient implements ClientInterface
{
    /** @var array<string, string> */
    public array $values = [];

    /** @var array<string, int|null> */
    public array $ttls = [];

    /** @var list<array<mixed>> */
    public array $commands = [];

    /**
     * @param array<mixed> $arguments
     */
    #[\Override]
    public function __call($method, $arguments)
    {
        $this->commands[] = [$method, ...$arguments];

        return match ($method) {
            'get' => $this->values[$arguments[0]] ?? null,
            'eval' => str_contains((string) $arguments[0], "redis.call('DEL'")
                ? $this->compareAndDelete($arguments)
                : $this->compareAndSet($arguments),
            'del' => $this->delete($arguments[0]),
            default => throw new \LogicException(sprintf('Unexpected Redis command "%s".', $method)),
        };
    }

    #[\Override]
    public function getCommandFactory(): FactoryInterface
    {
        throw new \LogicException('The command factory is not used by this test fake.');
    }

    #[\Override]
    public function getOptions(): OptionsInterface
    {
        throw new \LogicException('The options are not used by this test fake.');
    }

    #[\Override]
    public function connect(): void {}

    #[\Override]
    public function disconnect(): void {}

    #[\Override]
    public function getConnection(): ConnectionInterface
    {
        throw new \LogicException('The connection is not used by this test fake.');
    }

    /**
     * @param array<mixed> $arguments
     */
    #[\Override]
    public function createCommand($method, $arguments = []): CommandInterface
    {
        throw new \LogicException('Commands are not used by this test fake.');
    }

    #[\Override]
    public function executeCommand(CommandInterface $command): mixed
    {
        throw new \LogicException('Command execution is not used by this test fake.');
    }

    private function set(string $key, string $value): string
    {
        $this->values[$key] = $value;

        return 'OK';
    }

    /**
     * @param array<mixed> $arguments
     */
    private function compareAndSet(array $arguments): int
    {
        $key = (string) $arguments[2];
        $draftRevision = -1;
        $interactionRevision = -1;
        if (isset($this->values[$key])) {
            $payload = json_decode($this->values[$key], true);
            if (!is_array($payload)) {
                return 0;
            }
            $draftRevision = isset($payload['draft']) ? (int) ($payload['draft_revision'] ?? 0) : 0;
            if (is_array($payload['interaction'] ?? null)) {
                $interactionRevision = (int) ($payload['interaction_revision'] ?? 0);
            } elseif (!isset($payload['draft']) && isset($payload['telegram_user_id'], $payload['chat_id'])) {
                $interactionRevision = 0;
            }
        }

        if ($draftRevision !== (int) $arguments[3] || $interactionRevision !== (int) $arguments[4]) {
            return 0;
        }

        $ttl = (int) $arguments[5];
        $this->set($key, (string) $arguments[6]);
        $this->ttls[$key] = $ttl > 0 ? $ttl : null;

        return 1;
    }

    /**
     * @param array<mixed> $arguments
     */
    private function compareAndDelete(array $arguments): int
    {
        $key = (string) $arguments[2];
        if (!isset($this->values[$key])) {
            return 1;
        }
        $payload = json_decode($this->values[$key], true);
        if (!is_array($payload)) {
            return 0;
        }
        $revision = isset($payload['draft']) ? (int) ($payload['draft_revision'] ?? 0) : 0;
        if ($revision !== (int) $arguments[3]) {
            return 0;
        }

        $this->delete($key);

        return 1;
    }

    private function delete(string $key): int
    {
        unset($this->values[$key]);

        return 1;
    }
}
