<?php

declare(strict_types=1);

namespace App\Tests\Integration\Outbox;

use App\Core\Application\CommandExecution\CommandExecutionStoreInterface;
use App\Core\Application\Message\AsyncCommandQueueInterface;
use App\Core\Application\Message\InteractiveMessageInterface;
use App\Core\Application\Messenger\CommandFence;
use App\Core\Infrastructure\Messenger\MessageBusDispatcher;
use App\Core\Infrastructure\Outbox\CommandFenceMiddleware;
use App\Core\Infrastructure\Outbox\DoctrineAsyncCommandQueue;
use App\Core\Infrastructure\Outbox\OutboxEnvelope;
use App\Core\Infrastructure\Outbox\OutboxPublisher;
use App\Core\Infrastructure\Outbox\SelectiveDoctrineTransactionMiddleware;
use App\Core\Infrastructure\Persistence\Doctrine\Repository\OutboxRepository;
use App\Core\Infrastructure\Persistence\Doctrine\Transaction\DomainEventTransactionCoordinator;
use App\Presentation\Telegram\Infrastructure\Persistence\Doctrine\DoctrineTelegramChatFenceLock;
use App\Presentation\Telegram\Infrastructure\Persistence\Doctrine\DoctrineTelegramChatFenceValidator;
use App\Presentation\Telegram\Interaction\TelegramChatFenceContext;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use App\Tests\Integration\PostgreSql\PostgreSqlTestDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class AsyncCommandOutboxIntegrationTest extends PostgreSqlIntegrationTestCase
{
    public function testStaleFencedCommandDoesNotPersistOrPublishAnAsyncMessage(): void
    {
        $chatId = random_int(1_000_000_000, 1_900_000_000);
        $telegramUserId = random_int(1_000_000_000, 1_900_000_000);
        $fenceConnection = PostgreSqlTestDatabase::connect($this->database()->connectionUrl())->connection();
        $lock = new DoctrineTelegramChatFenceLock($fenceConnection);
        $staleToken = $lock->tryAcquireAndIncrement($chatId);
        self::assertNotNull($staleToken);
        $lock->release($chatId);
        $newerToken = $lock->tryAcquireAndIncrement($chatId);
        self::assertNotNull($newerToken);
        $lock->release($chatId);
        $fenceConnection->close();

        $context = new TelegramChatFenceContext(new NativeClock('UTC'));
        $context->begin(
            new CommandFence(CommandFence::TELEGRAM_PRIVATE_CHAT, $chatId, $staleToken, PHP_INT_MAX),
            $telegramUserId,
            0,
        );
        $entityManager = $this->entityManager();
        $queue = $this->queue($entityManager, $context);
        $dispatcher = $this->dispatcher($queue, $context);
        $idempotencyKey = 'ah-03b-stale-' . bin2hex(random_bytes(8));

        try {
            $dispatcher->dispatchCommand(new EnqueueIntegrationCommand($idempotencyKey));
            self::fail('A stale fenced command must be rejected before its handler enqueues work.');
        } catch (\App\Core\Application\Messenger\CommandFenceRejectedException) {
            self::assertFalse($entityManager->getConnection()->isTransactionActive());
        } finally {
            $context->end();
        }

        $executionStore = static::getContainer()->get(CommandExecutionStoreInterface::class);
        self::assertNull($executionStore->findByIdempotencyKey($idempotencyKey));
        self::assertSame(0, $this->outboxRepository()->countPending());

        $publisherBus = $this->createMock(MessageBusInterface::class);
        $publisherBus->expects(self::never())->method('dispatch');
        self::assertSame(0, (new OutboxPublisher($this->outboxRepository(), $publisherBus))->publishBatch());
    }

    public function testCommittedOutboxRowSurvivesBeforePublicationAndIsPublishedLater(): void
    {
        $context = new TelegramChatFenceContext(new NativeClock('UTC'));
        $entityManager = $this->entityManager();
        $dispatcher = $this->dispatcher($this->queue($entityManager, $context), $context);
        $idempotencyKey = 'ah-03b-recover-' . bin2hex(random_bytes(8));

        $dispatcher->dispatchCommand(new EnqueueIntegrationCommand($idempotencyKey));

        $entityManager->clear();
        $entityManager->getConnection()->close();
        self::assertSame(1, $this->outboxRepository()->countPending());

        $publisherBus = $this->createMock(MessageBusInterface::class);
        $publisherBus->expects(self::once())
            ->method('dispatch')
            ->with(
                self::callback(static function (object $message) use ($idempotencyKey): bool {
                    self::assertInstanceOf(OutboxEnvelope::class, $message);
                    self::assertTrue($message->isApplicationCommand());
                    self::assertSame(IntegrationAsyncMessage::TYPE, $message->messageType);
                    self::assertSame($idempotencyKey, $message->idempotencyKey);

                    return true;
                }),
                self::anything(),
            )
            ->willReturnCallback(static fn(object $message, array $stamps): Envelope => new Envelope($message, $stamps));

        self::assertSame(1, (new OutboxPublisher($this->outboxRepository(), $publisherBus))->publishBatch());
        self::assertSame(0, $this->outboxRepository()->countPending());
        self::assertSame(
            'published',
            $this->database()->connection()->fetchOne(
                'SELECT status FROM outbox_messages WHERE idempotency_key = :idempotency_key',
                ['idempotency_key' => $idempotencyKey],
            ),
        );
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    private function queue(EntityManagerInterface $entityManager, TelegramChatFenceContext $context): AsyncCommandQueueInterface
    {
        $container = static::getContainer();
        $connection = $entityManager->getConnection();
        $coordinator = $container->get(DomainEventTransactionCoordinator::class);
        self::assertInstanceOf(DomainEventTransactionCoordinator::class, $coordinator);

        $executionStore = $container->get(CommandExecutionStoreInterface::class);
        self::assertInstanceOf(CommandExecutionStoreInterface::class, $executionStore);

        return new DoctrineAsyncCommandQueue(
            $entityManager,
            $executionStore,
            $this->outboxRepository(),
            $coordinator,
            $context,
            new DoctrineTelegramChatFenceValidator($connection, new NativeClock('UTC')),
        );
    }

    private function dispatcher(AsyncCommandQueueInterface $queue, TelegramChatFenceContext $context): MessageBusDispatcher
    {
        $registry = static::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $coordinator = static::getContainer()->get(DomainEventTransactionCoordinator::class);
        self::assertInstanceOf(DomainEventTransactionCoordinator::class, $coordinator);
        $validator = new DoctrineTelegramChatFenceValidator($this->entityManager()->getConnection(), new NativeClock('UTC'));
        $handler = new EnqueueIntegrationCommandHandler($queue);
        $bus = new MessageBus([
            new SelectiveDoctrineTransactionMiddleware($registry, $coordinator),
            new CommandFenceMiddleware($validator),
            new HandleMessageMiddleware(new HandlersLocator([
                EnqueueIntegrationCommand::class => [$handler],
            ])),
        ]);

        return new MessageBusDispatcher($bus, $this->createMock(MessageBusInterface::class), $context);
    }

    private function outboxRepository(): OutboxRepository
    {
        $repository = static::getContainer()->get(OutboxRepository::class);
        self::assertInstanceOf(OutboxRepository::class, $repository);

        return $repository;
    }
}

final readonly class EnqueueIntegrationCommand
{
    public function __construct(public string $idempotencyKey) {}
}

final readonly class EnqueueIntegrationCommandHandler
{
    public function __construct(private AsyncCommandQueueInterface $queue) {}

    public function __invoke(EnqueueIntegrationCommand $command): void
    {
        $this->queue->enqueueInteractive(new IntegrationAsyncMessage(), $command->idempotencyKey);
    }
}

final readonly class IntegrationAsyncMessage implements InteractiveMessageInterface
{
    public const string TYPE = 'ah-03b.integration-test';

    #[\Override]
    public function getCommandType(): string
    {
        return self::TYPE;
    }

    #[\Override]
    public function toPayload(): array
    {
        return ['purpose' => 'transactional outbox integration test'];
    }
}
