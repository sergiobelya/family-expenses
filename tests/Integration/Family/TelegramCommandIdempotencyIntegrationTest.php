<?php

declare(strict_types=1);

namespace App\Tests\Integration\Family;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Application\Command\CreateFamilyCommand;
use App\Family\Application\Command\CreateFamilyResult;
use App\Family\Application\Command\CreateInvitationCommand;
use App\Family\Application\Command\CreateInvitationResult;
use App\Family\Application\Command\UpdateFamilySettingsCommand;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Entity\FamilyMember;
use App\Identity\Domain\Entity\User;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

final class TelegramCommandIdempotencyIntegrationTest extends PostgreSqlIntegrationTestCase
{
    public function testFamilyCreationRedeliveryCreatesOnlyOneFamily(): void
    {
        $userId = $this->createUser();
        $command = new CreateFamilyCommand(
            userId: $userId,
            name: 'Redelivery family',
            timezone: 'UTC',
            defaultExpenseCurrency: 'USD',
            reportingCurrency: 'USD',
            idempotencyKey: 'telegram-update:1001:family.create',
        );

        $first = $this->dispatcher()->dispatchCommand($command);
        $second = $this->dispatcher()->dispatchCommand($command);

        self::assertInstanceOf(CreateFamilyResult::class, $first);
        self::assertInstanceOf(CreateFamilyResult::class, $second);
        self::assertTrue($first->familyId->equals($second->familyId));
        self::assertSame(1, (int) $this->database()->connection()->fetchOne('SELECT COUNT(*) FROM families'));
    }

    public function testInvitationCreationRedeliveryReturnsTheSameInvitation(): void
    {
        $userId = $this->createUser();
        $family = Family::create(
            name: 'Invitation redelivery family',
            timezone: new Timezone('UTC'),
            defaultExpenseCurrency: new CurrencyCode('USD'),
            reportingCurrency: new CurrencyCode('USD'),
            creatorUserId: $userId,
        );
        $entityManager = $this->entityManager();
        $entityManager->persist($family);
        $entityManager->persist(FamilyMember::join($family->getId(), $userId));
        $entityManager->flush();
        $entityManager->clear();

        $command = new CreateInvitationCommand(
            familyId: $family->getId(),
            createdByUserId: $userId,
            maxUses: 1,
            expiresInHours: 48,
            idempotencyKey: 'telegram-update:1002:family.invitation.create',
        );

        $first = $this->dispatcher()->dispatchCommand($command);
        $second = $this->dispatcher()->dispatchCommand($command);

        self::assertInstanceOf(CreateInvitationResult::class, $first);
        self::assertInstanceOf(CreateInvitationResult::class, $second);
        self::assertTrue($first->invitationId->equals($second->invitationId));
        self::assertSame($first->rawToken, $second->rawToken);
        self::assertSame(1, (int) $this->database()->connection()->fetchOne('SELECT COUNT(*) FROM invitations'));
    }

    public function testFamilySettingsRedeliveryCommitsOneExecution(): void
    {
        $userId = $this->createUser();
        $family = Family::create(
            name: 'Settings redelivery family',
            timezone: new Timezone('UTC'),
            defaultExpenseCurrency: new CurrencyCode('USD'),
            reportingCurrency: new CurrencyCode('USD'),
            creatorUserId: $userId,
        );
        $entityManager = $this->entityManager();
        $entityManager->persist($family);
        $entityManager->persist(FamilyMember::join($family->getId(), $userId));
        $entityManager->flush();
        $entityManager->clear();
        $command = new UpdateFamilySettingsCommand(
            familyId: $family->getId(),
            updatedByUserId: $userId,
            name: 'Updated once',
            idempotencyKey: 'telegram-update:1003:family.settings.update',
        );

        $this->dispatcher()->dispatchCommand($command);
        $this->dispatcher()->dispatchCommand($command);

        self::assertSame('Updated once', $this->database()->connection()->fetchOne(
            'SELECT name FROM families WHERE id = :id',
            ['id' => (string) $family->getId()],
        ));
        self::assertSame(1, (int) $this->database()->connection()->fetchOne(
            'SELECT COUNT(*) FROM command_executions WHERE idempotency_key = :key',
            ['key' => 'telegram-update:1003:family.settings.update'],
        ));
    }

    private function createUser(): UserId
    {
        $userId = UserId::generate();
        $this->entityManager()->persist(User::create(random_int(100_000_000, 900_000_000), id: $userId));
        $this->entityManager()->flush();
        $this->entityManager()->clear();

        return $userId;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        if (!$entityManager instanceof EntityManagerInterface) {
            throw new RuntimeException('The configured manager is not a Doctrine ORM entity manager.');
        }

        return $entityManager;
    }

    private function dispatcher(): MessageBusDispatcherInterface
    {
        /** @var MessageBusDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get(MessageBusDispatcherInterface::class);

        return $dispatcher;
    }
}
