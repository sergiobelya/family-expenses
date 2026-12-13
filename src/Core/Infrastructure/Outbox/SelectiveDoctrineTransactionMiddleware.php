<?php

namespace App\Core\Infrastructure\Outbox;

use App\Core\Infrastructure\Persistence\Doctrine\Transaction\DomainEventTransactionCoordinator;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use InvalidArgumentException;

final readonly class SelectiveDoctrineTransactionMiddleware implements MiddlewareInterface
{
    public function __construct(
        private ManagerRegistry $managerRegistry,
        private DomainEventTransactionCoordinator $domainEventTransactionCoordinator,
        private ?string $entityManagerName = null,
    ) {}

    #[\Override]
    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $message = $envelope->getMessage();
        if ($message instanceof OutboxEnvelope && $message->isApplicationCommand()) {
            return $stack->next()->handle($envelope, $stack);
        }

        try {
            $entityManager = $this->managerRegistry->getManager($this->entityManagerName);
        } catch (InvalidArgumentException $exception) {
            throw new UnrecoverableMessageHandlingException($exception->getMessage(), 0, $exception);
        }

        if (!$entityManager instanceof EntityManagerInterface) {
            throw new UnrecoverableMessageHandlingException('The configured manager is not an ORM entity manager.');
        }

        return $this->handleTransaction($entityManager, $envelope, $stack);
    }

    private function handleTransaction(
        EntityManagerInterface $entityManager,
        Envelope $envelope,
        StackInterface $stack,
    ): Envelope {
        $connection = $entityManager->getConnection();
        $this->domainEventTransactionCoordinator->beginTransaction($connection);
        $success = false;

        try {
            $dispatchedEventCount = $this->domainEventTransactionCoordinator->getDispatchedEventCount();
            $envelope = $stack->next()->handle($envelope, $stack);
            $entityManager->flush();
            $this->domainEventTransactionCoordinator->flushAfterInTransactionEvents($entityManager, $dispatchedEventCount);
            $this->domainEventTransactionCoordinator->commit($connection);
            $success = true;

            return $envelope;
        } catch (HandlerFailedException $exception) {
            throw new HandlerFailedException(
                $exception->getEnvelope()->withoutAll(HandledStamp::class),
                $exception->getWrappedExceptions(),
            );
        } finally {
            if (!$success) {
                $this->domainEventTransactionCoordinator->rollBack($connection);
            }
        }
    }
}
