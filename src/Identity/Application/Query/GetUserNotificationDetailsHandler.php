<?php

namespace App\Identity\Application\Query;

use App\Identity\Domain\Repository\UserRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetUserNotificationDetailsHandler
{
    public function __construct(private UserRepositoryInterface $userRepository) {}

    public function __invoke(GetUserNotificationDetailsQuery $query): ?UserNotificationDetails
    {
        $user = $this->userRepository->findById($query->userId);
        if ($user === null) {
            return null;
        }

        return new UserNotificationDetails(
            $user->getTelegramUserId(),
            $user->getLanguage(),
            $user->getDisplayName(),
        );
    }
}
