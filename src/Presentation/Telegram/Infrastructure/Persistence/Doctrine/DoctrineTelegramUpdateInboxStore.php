<?php

namespace App\Presentation\Telegram\Infrastructure\Persistence\Doctrine;

use App\Presentation\Telegram\Inbox\TelegramUpdateInboxEntry;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxStoreInterface;
use App\Presentation\Telegram\Infrastructure\Persistence\Doctrine\Entity\TelegramUpdateInbox;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use LogicException;

final readonly class DoctrineTelegramUpdateInboxStore implements TelegramUpdateInboxStoreInterface
{
    /** @var EntityRepository<TelegramUpdateInbox> */
    private EntityRepository $repository;

    public function __construct(private EntityManagerInterface $entityManager)
    {
        $this->repository = $this->entityManager->getRepository(TelegramUpdateInbox::class);
    }

    #[\Override]
    public function recordIfUnprocessed(int $updateId): bool
    {
        $existing = $this->repository->findOneBy(['updateId' => $updateId]);
        if ($existing !== null) {
            return $existing->getProcessedAt() === null;
        }

        $inbox = new TelegramUpdateInbox($updateId);
        $this->entityManager->persist($inbox);
        $this->entityManager->flush();

        return true;
    }

    #[\Override]
    public function markProcessed(int $updateId): void
    {
        $inbox = $this->repository->findOneBy(['updateId' => $updateId]);
        if ($inbox === null) {
            throw new LogicException('Cannot mark an unrecorded Telegram update as processed.');
        }

        $inbox->markAsProcessed();
        $this->entityManager->flush();
    }

    #[\Override]
    public function getLatestReceivedUpdate(): ?TelegramUpdateInboxEntry
    {
        $inbox = $this->repository->findOneBy([], ['receivedAt' => 'DESC', 'updateId' => 'DESC']);
        if ($inbox === null) {
            return null;
        }

        return new TelegramUpdateInboxEntry(
            $inbox->getUpdateId(),
            $inbox->getReceivedAt(),
            $inbox->getProcessedAt(),
        );
    }
}
