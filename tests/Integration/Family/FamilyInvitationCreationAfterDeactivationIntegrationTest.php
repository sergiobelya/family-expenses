<?php

declare(strict_types=1);

namespace App\Tests\Integration\Family;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Application\Command\CreateInvitationCommand;
use App\Family\Application\Command\DeactivateFamilyMemberCommand;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Entity\FamilyMember;
use App\Identity\Domain\Entity\User;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;

final class FamilyInvitationCreationAfterDeactivationIntegrationTest extends PostgreSqlIntegrationTestCase
{
    public function testDeactivatedMemberCannotCreateAnInvitationAfterDeactivationCommits(): void
    {
        $family = Family::create(
            'Post-deactivation invitation family',
            new Timezone('UTC'),
            new CurrencyCode('USD'),
            new CurrencyCode('USD'),
        );
        $actorId = UserId::generate();
        $deactivatedUserId = UserId::generate();
        $deactivatedMember = FamilyMember::join($family->getId(), $deactivatedUserId);
        $entityManager = $this->entityManager();
        $entityManager->persist($family);
        $entityManager->persist(User::create(random_int(100_000_000, 900_000_000), id: $actorId));
        $entityManager->persist(User::create(random_int(100_000_000, 900_000_000), id: $deactivatedUserId));
        $entityManager->persist(FamilyMember::join($family->getId(), $actorId));
        $entityManager->persist($deactivatedMember);
        $entityManager->flush();
        $entityManager->clear();

        $this->dispatcher()->dispatchCommand(new DeactivateFamilyMemberCommand(
            $family->getId(),
            $deactivatedMember->getId(),
            $actorId,
        ));

        try {
            $this->dispatcher()->dispatchCommand(new CreateInvitationCommand(
                $family->getId(),
                $deactivatedUserId,
                maxUses: 1,
            ));
            self::fail('A deactivated family member must not create an invitation.');
        } catch (HandlerFailedException $exception) {
            self::assertTrue($this->hasWrappedException($exception, NotFamilyMemberException::class));
        }

        self::assertSame(
            0,
            (int) $this->database()->connection()->fetchOne(
                'SELECT COUNT(*) FROM invitations WHERE family_id = :familyId',
                ['familyId' => (string) $family->getId()],
            ),
        );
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

    private function hasWrappedException(HandlerFailedException $exception, string $className): bool
    {
        foreach ($exception->getWrappedExceptions() as $wrappedException) {
            if ($wrappedException instanceof $className) {
                return true;
            }
        }

        return false;
    }
}
