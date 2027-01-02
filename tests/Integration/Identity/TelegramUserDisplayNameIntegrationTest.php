<?php

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Identity\Application\Command\EnsureUserExistsCommand;
use App\Identity\Domain\Entity\User;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

final class TelegramUserDisplayNameIntegrationTest extends PostgreSqlIntegrationTestCase
{
    public function testTelegramProfileDisplayNameIsCreatedUpdatedAndPersisted(): void
    {
        /** @var MessageBusDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get(MessageBusDispatcherInterface::class);
        $user = $dispatcher->dispatchCommand(new EnsureUserExistsCommand(
            telegramUserId: 456789012,
            displayName: 'Ada',
        ));
        self::assertInstanceOf(User::class, $user);

        $dispatcher->dispatchCommand(new EnsureUserExistsCommand(
            telegramUserId: 456789012,
            displayName: 'Ada Lovelace',
        ));

        self::assertSame('Ada Lovelace', $this->database()->connection()->fetchOne(
            'SELECT display_name FROM users WHERE telegram_user_id = :telegram_user_id',
            ['telegram_user_id' => 456789012],
        ));

        $this->entityManager()->clear();
        $reloaded = $this->entityManager()->find(User::class, $user->getId());

        self::assertInstanceOf(User::class, $reloaded);
        self::assertSame('Ada Lovelace', $reloaded->getDisplayName());
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        if (!$entityManager instanceof EntityManagerInterface) {
            throw new RuntimeException('The configured manager is not a Doctrine ORM entity manager.');
        }

        return $entityManager;
    }
}
