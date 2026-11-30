<?php

namespace App\Identity\Infrastructure\Persistence\Doctrine\Repository;

use App\Identity\Domain\Entity\User;
use App\Identity\Domain\Repository\UserRepositoryInterface;
use App\Core\Domain\ValueObject\UserId;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;

final readonly class UserRepository implements UserRepositoryInterface
{
    /** @var EntityRepository<User> */
    private EntityRepository $repository;

    public function __construct(private EntityManagerInterface $entityManager)
    {
        $this->repository = $this->entityManager->getRepository(User::class);
    }

    #[\Override]
    public function save(User $user): void
    {
        $this->entityManager->persist($user);
    }

    #[\Override]
    public function findById(UserId $id): ?User
    {
        return $this->repository->find($id);
    }

    #[\Override]
    public function findByTelegramUserId(int $telegramUserId): ?User
    {
        return $this->repository->findOneBy(['telegramUserId' => $telegramUserId]);
    }
}
