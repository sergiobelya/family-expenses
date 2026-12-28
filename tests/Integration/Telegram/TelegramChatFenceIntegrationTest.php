<?php

declare(strict_types=1);

namespace App\Tests\Integration\Telegram;

use App\Core\Application\Messenger\CommandFence;
use App\Core\Application\Messenger\CommandFenceRejectedException;
use App\Presentation\Telegram\Infrastructure\Persistence\Doctrine\DoctrineTelegramChatFenceLock;
use App\Presentation\Telegram\Infrastructure\Persistence\Doctrine\DoctrineTelegramChatFenceValidator;
use App\Presentation\Telegram\Infrastructure\Persistence\Redis\RedisTelegramChatFencePublisher;
use App\Presentation\Telegram\Infrastructure\Persistence\Redis\RedisUserInteractionStateRepository;
use App\Presentation\Telegram\Infrastructure\Persistence\Redis\TelegramInteractionStateRedisKeys;
use App\Presentation\Telegram\Interaction\TelegramChatFenceContext;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Tests\Integration\PostgreSql\ConcurrentPostgreSqlOperations;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use App\Tests\Integration\PostgreSql\PostgreSqlOperationContext;
use App\Tests\Integration\PostgreSql\PostgreSqlTestDatabase;
use Doctrine\DBAL\Connection;
use Predis\Client;
use RuntimeException;
use Symfony\Component\Clock\NativeClock;

final class TelegramChatFenceIntegrationTest extends PostgreSqlIntegrationTestCase
{
    private Client $redis;

    private TelegramInteractionStateRedisKeys $keys;

    private string $redisPrefix;

    private int $chatId;

    private int $telegramUserId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $redisUrl = getenv('REDIS_URL_TEST');
        if (!is_string($redisUrl) || $redisUrl === '') {
            throw new RuntimeException('REDIS_URL_TEST must point to the isolated Redis integration database.');
        }

        $this->redis = new Client($redisUrl);
        $this->redisPrefix = 'integration:telegram-chat-fence:' . bin2hex(random_bytes(8)) . ':';
        $this->keys = new TelegramInteractionStateRedisKeys($this->redisPrefix);
        $this->chatId = random_int(1_000_000_000, 1_900_000_000);
        $this->telegramUserId = random_int(1_000_000_000, 1_900_000_000);
        $this->assertRedisContract();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->redis->del(
            $this->keys->meta($this->chatId),
            $this->keys->state($this->telegramUserId),
        );

        parent::tearDown();
    }

    public function testSessionAdvisoryLockSerializesSameChatAndAllowsDifferentChats(): void
    {
        $firstConnection = $this->database()->connection();
        $secondConnection = PostgreSqlTestDatabase::connect($this->database()->connectionUrl())->connection();
        $firstLock = new DoctrineTelegramChatFenceLock($firstConnection);
        $secondLock = new DoctrineTelegramChatFenceLock($secondConnection);

        $firstToken = $firstLock->tryAcquireAndIncrement($this->chatId);
        self::assertNotNull($firstToken);
        self::assertNull($secondLock->tryAcquireAndIncrement($this->chatId));

        $otherChatId = $this->chatId + 1;
        $otherToken = $secondLock->tryAcquireAndIncrement($otherChatId);
        self::assertSame(1, $otherToken);
        $secondLock->release($otherChatId);
        $firstLock->release($this->chatId);

        $secondToken = $secondLock->tryAcquireAndIncrement($this->chatId);
        self::assertNotNull($secondToken);
        self::assertGreaterThan($firstToken, $secondToken);
        $secondLock->release($this->chatId);
        $secondConnection->close();
    }

    public function testClosingTheDatabaseSessionReleasesItsChatLock(): void
    {
        $firstConnection = PostgreSqlTestDatabase::connect($this->database()->connectionUrl())->connection();
        $firstLock = new DoctrineTelegramChatFenceLock($firstConnection);
        $firstToken = $firstLock->tryAcquireAndIncrement($this->chatId);
        self::assertNotNull($firstToken);
        $firstConnection->close();

        $secondConnection = PostgreSqlTestDatabase::connect($this->database()->connectionUrl())->connection();
        $secondLock = new DoctrineTelegramChatFenceLock($secondConnection);
        $secondToken = $secondLock->tryAcquireAndIncrement($this->chatId);

        self::assertNotNull($secondToken);
        self::assertGreaterThan($firstToken, $secondToken);
        $secondLock->release($this->chatId);
        $secondConnection->close();
    }

    public function testDifferentChatsCanHoldLocksConcurrently(): void
    {
        $otherChatId = $this->chatId + 1;
        $operations = new ConcurrentPostgreSqlOperations($this->database());
        $results = $operations->run(
            function (Connection $connection, PostgreSqlOperationContext $context): array {
                $lock = new DoctrineTelegramChatFenceLock($connection);
                $token = $lock->tryAcquireAndIncrement($this->chatId);
                $context->pauseAt('both-chat-locks-held');
                $lock->release($this->chatId);

                return ['token' => $token];
            },
            function (Connection $connection, PostgreSqlOperationContext $context) use ($otherChatId): array {
                $lock = new DoctrineTelegramChatFenceLock($connection);
                $token = $lock->tryAcquireAndIncrement($otherChatId);
                $context->pauseAt('both-chat-locks-held');
                $lock->release($otherChatId);

                return ['token' => $token];
            },
        );

        self::assertSame(1, $results['first']['token']);
        self::assertSame(1, $results['second']['token']);
    }

    public function testRedisStateVersionSurvivesUpdatesAndRejectsAnOldFence(): void
    {
        $firstConnection = $this->database()->connection();
        $firstLock = new DoctrineTelegramChatFenceLock($firstConnection);
        $firstToken = $firstLock->tryAcquireAndIncrement($this->chatId);
        self::assertNotNull($firstToken);
        $clock = new NativeClock('UTC');
        $firstFence = new CommandFence(
            CommandFence::TELEGRAM_PRIVATE_CHAT,
            $this->chatId,
            $firstToken,
            $clock->now()->getTimestamp() + 240,
        );
        $publisher = new RedisTelegramChatFencePublisher($this->redis, $this->keys);
        $firstContext = new TelegramChatFenceContext($clock);
        $firstContext->begin($firstFence, $this->telegramUserId, $publisher->publish($firstFence, 600));
        $firstRepository = new RedisUserInteractionStateRepository($this->redis, $this->keys, $firstContext, 600);
        self::assertNull($firstRepository->get($this->telegramUserId));
        $firstState = new UserInteractionState($this->telegramUserId, 'expense', 'amount', ['revision' => 1], 501);
        $firstRepository->set($firstState);

        $firstLock->release($this->chatId);
        $secondConnection = PostgreSqlTestDatabase::connect($this->database()->connectionUrl())->connection();
        $secondLock = new DoctrineTelegramChatFenceLock($secondConnection);
        $secondToken = $secondLock->tryAcquireAndIncrement($this->chatId);
        self::assertNotNull($secondToken);
        self::assertGreaterThan($firstToken, $secondToken);
        $secondFence = new CommandFence(
            CommandFence::TELEGRAM_PRIVATE_CHAT,
            $this->chatId,
            $secondToken,
            $clock->now()->getTimestamp() + 240,
        );
        $secondContext = new TelegramChatFenceContext($clock);
        $secondContext->begin($secondFence, $this->telegramUserId, $publisher->publish($secondFence, 600));
        $secondRepository = new RedisUserInteractionStateRepository($this->redis, $this->keys, $secondContext, 600);
        self::assertEquals($firstState, $secondRepository->get($this->telegramUserId));

        $secondState = new UserInteractionState($this->telegramUserId, 'expense', 'amount', ['revision' => 2], 501);
        $secondRepository->set($secondState);
        try {
            $firstRepository->set($firstState);
            self::fail('A stale Redis state writer must be rejected after the newer fence is published.');
        } catch (CommandFenceRejectedException) {
            self::assertEquals($secondState, $secondRepository->get($this->telegramUserId));
        }

        $secondRepository->clear($this->telegramUserId);
        self::assertNull($secondRepository->get($this->telegramUserId));
        $recreatedState = new UserInteractionState($this->telegramUserId, 'expense', 'date', ['revision' => 3], 502);
        $secondRepository->set($recreatedState);
        self::assertSame(4, (int) $this->redis->hget($this->keys->meta($this->chatId), 'version'));
        self::assertSame(600, $this->redis->ttl($this->keys->meta($this->chatId)));

        $stateKey = $this->keys->state($this->telegramUserId);
        $this->redis->set($stateKey, 'expired-state');
        $this->redis->pexpire($stateKey, 1);
        for ($attempt = 0; $attempt < 20 && (int) $this->redis->pttl($stateKey) !== -2; ++$attempt) {
            usleep(10_000);
        }
        self::assertSame(-2, (int) $this->redis->pttl($stateKey));
        self::assertNull($secondRepository->get($this->telegramUserId));
        $afterExpiry = new UserInteractionState($this->telegramUserId, 'expense', 'store', ['revision' => 4], 502);
        $secondRepository->set($afterExpiry);
        self::assertSame(5, (int) $this->redis->hget($this->keys->meta($this->chatId), 'version'));

        $secondLock->release($this->chatId);
        $secondConnection->close();
    }

    public function testFenceRowShareLockOrdersTokenIncrementAfterCommandCommit(): void
    {
        $setupLock = new DoctrineTelegramChatFenceLock($this->database()->connection());
        $firstToken = $setupLock->tryAcquireAndIncrement($this->chatId);
        self::assertNotNull($firstToken);
        $setupLock->release($this->chatId);
        $fence = new CommandFence(
            CommandFence::TELEGRAM_PRIVATE_CHAT,
            $this->chatId,
            $firstToken,
            PHP_INT_MAX,
        );
        $results = (new ConcurrentPostgreSqlOperations($this->database()))->run(
            function (Connection $connection, PostgreSqlOperationContext $context) use ($fence): array {
                $connection->beginTransaction();
                (new DoctrineTelegramChatFenceValidator($connection, new NativeClock('UTC')))->assertCurrent($fence);
                $context->pauseAt('command-holds-fence-row');
                $tokenDuringCommand = (int) $connection->fetchOne(
                    'SELECT token FROM telegram_chat_fence WHERE chat_id = :chat_id',
                    ['chat_id' => $this->chatId],
                );
                $connection->commit();

                return ['token_during_command' => $tokenDuringCommand];
            },
            function (Connection $connection, PostgreSqlOperationContext $context) use ($fence): array {
                $context->pauseAt('before-token-increment');
                $lock = new DoctrineTelegramChatFenceLock($connection);
                $token = $lock->tryAcquireAndIncrement($fence->resourceId);
                if ($token !== null) {
                    $lock->release($fence->resourceId);
                }

                return ['token' => $token];
            },
            static function (int $workerIndex, string $pauseName, callable $releaseWorker): void {
                static $commandPaused = false;
                static $incrementPaused = false;

                if ($workerIndex === 0 && $pauseName === 'command-holds-fence-row') {
                    $commandPaused = true;
                }
                if ($workerIndex === 1 && $pauseName === 'before-token-increment') {
                    $incrementPaused = true;
                }
                if ($commandPaused && $incrementPaused) {
                    $releaseWorker(1);
                    usleep(100_000);
                    $releaseWorker(0);
                }
            },
        );

        self::assertSame($firstToken, $results['first']['token_during_command']);
        self::assertSame($firstToken + 1, $results['second']['token']);

        $connection = PostgreSqlTestDatabase::connect($this->database()->connectionUrl())->connection();
        $connection->beginTransaction();
        try {
            (new DoctrineTelegramChatFenceValidator($connection, new NativeClock('UTC')))->assertCurrent($fence);
            self::fail('A command carrying an old fence token must not pass validation.');
        } catch (CommandFenceRejectedException) {
            $connection->rollBack();
        } finally {
            $connection->close();
        }
    }

    private function assertRedisContract(): void
    {
        $info = $this->redis->info('server');
        $version = $info['Server']['redis_version'] ?? $info['server']['redis_version'] ?? null;
        self::assertIsString($version);
        self::assertTrue(version_compare($version, '8.0.0', '>='));

        $configuration = $this->redis->config('GET', 'maxmemory-policy');
        $policy = is_array($configuration)
            ? ($configuration['maxmemory-policy'] ?? $configuration[1] ?? null)
            : null;
        self::assertSame('noeviction', $policy);
    }
}
