<?php

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Entity\FamilyMember;
use App\Identity\Application\Command\ChangeUserLanguageCommand;
use App\Identity\Application\Command\SwitchActiveFamilyCommand;
use App\Identity\Domain\Entity\User;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

final class TelegramPreferenceIdempotencyIntegrationTest extends PostgreSqlIntegrationTestCase
{
    public function testLanguageAndFamilySelectionRedeliverWithoutRepeatingTheirWrites(): void
    {
        $user = User::create(345678901);
        $family = Family::create(
            name: 'Preference redelivery family',
            timezone: Timezone::fromString('UTC'),
            defaultExpenseCurrency: CurrencyCode::fromString('USD'),
            reportingCurrency: CurrencyCode::fromString('USD'),
            creatorUserId: $user->getId(),
        );
        $entityManager = $this->entityManager();
        $entityManager->persist($user);
        $entityManager->persist($family);
        $entityManager->persist(FamilyMember::join($family->getId(), $user->getId()));
        $entityManager->flush();
        $entityManager->clear();
        /** @var MessageBusDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get(MessageBusDispatcherInterface::class);

        $language = new ChangeUserLanguageCommand(
            $user->getId(),
            'uk',
            'telegram-update:3001:identity.language.change',
        );
        $dispatcher->dispatchCommand($language);
        $dispatcher->dispatchCommand($language);

        $switch = new SwitchActiveFamilyCommand(
            $user->getId(),
            $family->getId(),
            'telegram-update:3002:identity.active_family.select',
        );
        $dispatcher->dispatchCommand($switch);
        $dispatcher->dispatchCommand($switch);

        self::assertSame('uk', $this->database()->connection()->fetchOne(
            'SELECT language FROM users WHERE id = :id',
            ['id' => (string) $user->getId()],
        ));
        self::assertSame((string) $family->getId(), $this->database()->connection()->fetchOne(
            'SELECT active_family_id FROM users WHERE id = :id',
            ['id' => (string) $user->getId()],
        ));
        self::assertSame(2, (int) $this->database()->connection()->fetchOne(
            'SELECT COUNT(*) FROM command_executions WHERE idempotency_key IN (:language_key, :switch_key)',
            [
                'language_key' => 'telegram-update:3001:identity.language.change',
                'switch_key' => 'telegram-update:3002:identity.active_family.select',
            ],
        ));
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
