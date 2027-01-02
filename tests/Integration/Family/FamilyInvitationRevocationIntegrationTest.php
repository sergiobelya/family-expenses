<?php

declare(strict_types=1);

namespace App\Tests\Integration\Family;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Application\Command\DeactivateFamilyMemberCommand;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Entity\FamilyMember;
use App\Family\Domain\Entity\Invitation;
use App\Identity\Domain\Entity\User;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

final class FamilyInvitationRevocationIntegrationTest extends PostgreSqlIntegrationTestCase
{
    public function testDeactivationRevokesOnlyActiveUnexpiredInvitationsInItsFamily(): void
    {
        $fixture = $this->seedInvitations();

        $this->dispatcher()->dispatchCommand(new DeactivateFamilyMemberCommand(
            $fixture['family']->getId(),
            $fixture['member']->getId(),
            $fixture['actorId'],
        ));

        self::assertNotNull($this->invitationRevokedAt($fixture['active']));
        self::assertNull($this->invitationRevokedAt($fixture['expired']));
        self::assertSame(
            $fixture['previousRevocation']->format('Y-m-d H:i:s'),
            $this->invitationRevokedAt($fixture['alreadyRevoked']),
        );
        self::assertNull($this->invitationRevokedAt($fixture['unrelated']));
    }

    /**
     * @return array{
     *     family: Family,
     *     member: FamilyMember,
     *     actorId: UserId,
     *     active: Invitation,
     *     expired: Invitation,
     *     alreadyRevoked: Invitation,
     *     unrelated: Invitation,
     *     previousRevocation: \DateTimeImmutable
     * }
     */
    private function seedInvitations(): array
    {
        $entityManager = $this->entityManager();
        $family = $this->createFamily();
        $otherFamily = $this->createFamily();
        $actorId = UserId::generate();
        $deactivatedUserId = UserId::generate();
        $member = FamilyMember::join($family->getId(), $deactivatedUserId);
        foreach ([$actorId, $deactivatedUserId] as $userId) {
            $entityManager->persist(User::create(random_int(100_000_000, 900_000_000), id: $userId));
        }
        $entityManager->persist($family);
        $entityManager->persist($otherFamily);
        $entityManager->persist(FamilyMember::join($family->getId(), $actorId));
        $entityManager->persist($member);

        $active = Invitation::create($family->getId(), $deactivatedUserId, 'active-token-hash');
        $expired = Invitation::create(
            $family->getId(),
            $deactivatedUserId,
            'expired-token-hash',
            expiresAt: new \DateTimeImmutable('2021-01-02T00:00:00+00:00'),
            now: new \DateTimeImmutable('2021-01-01T00:00:00+00:00'),
        );
        $alreadyRevoked = Invitation::create($family->getId(), $deactivatedUserId, 'revoked-token-hash');
        $previousRevocation = new \DateTimeImmutable('2024-01-02T03:04:05+00:00');
        $alreadyRevoked->revoke($actorId, $previousRevocation);
        $unrelated = Invitation::create($otherFamily->getId(), $actorId, 'other-family-token-hash');
        foreach ([$active, $expired, $alreadyRevoked, $unrelated] as $invitation) {
            $entityManager->persist($invitation);
        }
        $entityManager->flush();
        $entityManager->clear();

        return compact(
            'family',
            'member',
            'actorId',
            'active',
            'expired',
            'alreadyRevoked',
            'unrelated',
            'previousRevocation',
        );
    }

    private function createFamily(): Family
    {
        return Family::create(
            'Invitation revocation family',
            new Timezone('UTC'),
            new CurrencyCode('USD'),
            new CurrencyCode('USD'),
        );
    }

    private function invitationRevokedAt(Invitation $invitation): ?string
    {
        $value = $this->database()->connection()->fetchOne(
            'SELECT revoked_at FROM invitations WHERE id = :id',
            ['id' => (string) $invitation->getId()],
        );

        return $value === false || $value === null ? null : (string) $value;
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
