<?php

declare(strict_types=1);

namespace App\Tests\Integration\Family;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Core\Infrastructure\Persistence\Doctrine\Transaction\DomainEventTransactionCoordinator;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Family\Application\Command\JoinFamilyByInvitationCommand;
use App\Family\Application\Command\JoinFamilyByInvitationResult;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Entity\FamilyMember;
use App\Family\Domain\Entity\Invitation;
use App\Family\Domain\Enum\FamilyMemberStatus;
use App\Family\Domain\Exception\InvitationRevokedException;
use App\Family\Domain\Exception\InvitationLimitExceededException;
use App\Family\Application\Security\InvitationTokenHasher;
use App\Family\Domain\Repository\FamilyMemberRepositoryInterface;
use App\Family\Domain\Repository\InvitationRepositoryInterface;
use App\Family\Application\Message\NotifyFamilyMemberJoinedMessage;
use App\Identity\Domain\Entity\User;
use App\Identity\Domain\Repository\UserRepositoryInterface;
use App\Tests\Integration\PostgreSql\ConcurrentPostgreSqlOperations;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use App\Tests\Integration\PostgreSql\PostgreSqlOperationContext;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use RuntimeException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;

final class JoinFamilyByInvitationIntegrationTest extends PostgreSqlIntegrationTestCase
{
    private EntityManagerInterface $entityManager;

    private Family $family;

    private InvitationTokenHasher $tokenHasher;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $entityManager = static::getContainer()->get('doctrine')->getManager();
        if (!$entityManager instanceof EntityManagerInterface) {
            throw new RuntimeException('The configured manager is not a Doctrine ORM entity manager.');
        }

        $this->entityManager = $entityManager;
        $this->tokenHasher = new InvitationTokenHasher();
        $this->family = Family::create(
            'Join Test Family',
            new Timezone('UTC'),
            new CurrencyCode('USD'),
            new CurrencyCode('USD'),
        );

        $this->entityManager->persist($this->family);
        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    public function testPostFlushRunsWhileJoinTransactionIsActive(): void
    {
        $token = 'post-flush-transaction-token';
        $this->createInvitation($token, maxUses: 1);
        $userId = $this->createUser();
        $connection = $this->entityManager->getConnection();
        $observer = new class ($connection) {
            /** @var list<bool> */
            public array $transactionStates = [];

            public function __construct(private readonly Connection $connection) {}

            public function postFlush(PostFlushEventArgs $args): void
            {
                $this->transactionStates[] = $this->connection->isTransactionActive();
            }
        };
        $eventManager = $this->entityManager->getEventManager();
        $eventManager->addEventListener([Events::postFlush], $observer);

        try {
            $this->dispatcher()->dispatchCommand(new JoinFamilyByInvitationCommand($token, $userId));
        } finally {
            $eventManager->removeEventListener([Events::postFlush], $observer);
        }

        self::assertNotEmpty($observer->transactionStates);
        self::assertNotContains(false, $observer->transactionStates);
    }

    public function testAfterCommitActiveFamilySwitchPersistsBeforeJoinCommandReturns(): void
    {
        $token = 'persist-active-family-token';
        $this->createInvitation($token, maxUses: 1);
        $userId = $this->createUser();

        $this->dispatcher()->dispatchCommand(new JoinFamilyByInvitationCommand($token, $userId));
        $this->entityManager->clear();

        /** @var UserRepositoryInterface $userRepository */
        $userRepository = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedUser = $userRepository->findById($userId);

        self::assertNotNull($reloadedUser);
        $activeFamilyId = $reloadedUser->getActiveFamilyId();
        self::assertNotNull($activeFamilyId);
        self::assertTrue($this->family->getId()->equals($activeFamilyId));
    }

    public function testAfterCommitActiveFamilySwitchIsNotDispatchedWhenJoinRollsBack(): void
    {
        $token = 'rollback-active-family-token';
        $this->createInvitation($token, maxUses: 1);
        $userId = $this->createUser();
        $connection = $this->entityManager->getConnection();
        /** @var DomainEventTransactionCoordinator $transactionCoordinator */
        $transactionCoordinator = static::getContainer()->get(DomainEventTransactionCoordinator::class);
        $transactionCoordinator->beginTransaction($connection);

        $this->dispatcher()->dispatchCommand(new JoinFamilyByInvitationCommand($token, $userId));
        self::assertTrue($connection->isTransactionActive());
        $transactionCoordinator->rollBack($connection);
        $this->entityManager->clear();

        /** @var UserRepositoryInterface $userRepository */
        $userRepository = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedUser = $userRepository->findById($userId);

        self::assertNotNull($reloadedUser);
        self::assertNull($reloadedUser->getActiveFamilyId());
    }

    public function testAlreadyMemberDoesNotConsumeInvitationUse(): void
    {
        $token = 'already-member-token';
        $invitation = $this->createInvitation($token, maxUses: 1);
        $userId = UserId::generate();
        $this->entityManager->persist(FamilyMember::join($this->family->getId(), $userId));
        $this->entityManager->flush();
        $this->entityManager->clear();

        $result = $this->dispatcher()->dispatchCommand(new JoinFamilyByInvitationCommand($token, $userId));

        self::assertInstanceOf(JoinFamilyByInvitationResult::class, $result);
        self::assertTrue($result->alreadyMember);
        self::assertSame(0, $this->invitationUseCount($invitation));
    }

    public function testRejoiningRefreshesStaleManagedMembershipBeforeReactivation(): void
    {
        $token = 'reactivate-stale-membership-token';
        $invitation = $this->createInvitation($token, maxUses: 1);
        $userId = UserId::generate();
        $member = FamilyMember::join($this->family->getId(), $userId);
        $this->entityManager->persist($member);
        $this->entityManager->flush();
        $this->entityManager->clear();

        /** @var FamilyMemberRepositoryInterface $memberRepository */
        $memberRepository = static::getContainer()->get(FamilyMemberRepositoryInterface::class);
        $managedMembership = $memberRepository->findByFamilyAndUserIncludingInactive($this->family->getId(), $userId);
        self::assertNotNull($managedMembership);
        self::assertSame(FamilyMemberStatus::ACTIVE, $managedMembership->getStatus());

        $this->database()->connection()->executeStatement(
            'UPDATE family_members SET status = :status WHERE id = :id',
            [
                'status' => FamilyMemberStatus::INACTIVE->value,
                'id' => $member->getId()->toRfc4122(),
            ],
        );

        $result = $this->dispatcher()->dispatchCommand(new JoinFamilyByInvitationCommand($token, $userId));

        self::assertInstanceOf(JoinFamilyByInvitationResult::class, $result);
        self::assertFalse($result->alreadyMember);
        self::assertSame(1, $this->invitationUseCount($invitation));

        $this->entityManager->clear();
        $rejoinedMembership = $memberRepository->findByFamilyAndUserIncludingInactive($this->family->getId(), $userId);
        self::assertNotNull($rejoinedMembership);
        self::assertSame(FamilyMemberStatus::ACTIVE, $rejoinedMembership->getStatus());
    }

    public function testLockedInvitationReadRefreshesAlreadyManagedInvitation(): void
    {
        $token = 'stale-revoked-invitation-token';
        $invitation = $this->createInvitation($token, maxUses: 1);
        $joinerId = $this->createUser();
        $tokenHash = $this->tokenHasher->hash($token);
        $invitationRepository = static::getContainer()->get(InvitationRepositoryInterface::class);
        self::assertInstanceOf(InvitationRepositoryInterface::class, $invitationRepository);
        $managedInvitation = $invitationRepository->findByTokenHash($tokenHash);
        self::assertNotNull($managedInvitation);
        self::assertFalse($managedInvitation->isRevoked());

        $this->database()->connection()->executeStatement(
            'UPDATE invitations SET revoked_at = :revokedAt WHERE id = :id',
            [
                'revokedAt' => '2026-01-02 03:04:05',
                'id' => (string) $invitation->getId(),
            ],
        );

        try {
            $this->dispatcher()->dispatchCommand(new JoinFamilyByInvitationCommand($token, $joinerId));
            self::fail('A stale managed invitation must not be consumed after database revocation.');
        } catch (HandlerFailedException $exception) {
            self::assertTrue($this->containsWrappedException($exception, InvitationRevokedException::class));
        }

        self::assertSame(0, $this->invitationUseCount($invitation));
    }

    public function testJoinQueuesNotificationsForOtherMembersInThatFamilyOnly(): void
    {
        $familyRecipientId = $this->createUser();
        $otherFamilyRecipientId = $this->createUser();
        $otherFamily = Family::create(
            'Other Join Test Family',
            new Timezone('UTC'),
            new CurrencyCode('USD'),
            new CurrencyCode('USD'),
        );
        $this->entityManager->persist($otherFamily);
        $this->entityManager->persist(FamilyMember::join($this->family->getId(), $familyRecipientId));
        $this->entityManager->persist(FamilyMember::join($otherFamily->getId(), $otherFamilyRecipientId));
        $this->entityManager->flush();
        $this->entityManager->clear();

        $token = 'notification-recipient-scope-token';
        $this->createInvitation($token, maxUses: 1);
        $joinedUserId = $this->createUser();

        $result = $this->dispatcher()->dispatchCommand(new JoinFamilyByInvitationCommand($token, $joinedUserId));

        self::assertInstanceOf(JoinFamilyByInvitationResult::class, $result);
        self::assertFalse($result->alreadyMember);

        $recipientIds = $this->database()->connection()->fetchFirstColumn(
            <<<'SQL'
                SELECT request_payload ->> 'recipient_user_id'
                FROM command_executions
                WHERE command_type = :commandType
                SQL,
            ['commandType' => NotifyFamilyMemberJoinedMessage::TYPE],
        );
        self::assertSame([(string) $familyRecipientId], $recipientIds);
    }

    public function testConcurrentJoinBySameUserCreatesOneMembershipAndOneUse(): void
    {
        $token = 'same-user-concurrent-token';
        $invitation = $this->createInvitation($token, maxUses: 1);
        $userId = UserId::generate();
        $results = $this->runConcurrentJoins($token, $userId, $userId);

        sort($results);
        self::assertSame(['already_member', 'joined'], $results);
        self::assertSame(1, $this->invitationUseCount($invitation));
        self::assertSame(1, $this->familyMemberCount($userId));
    }

    public function testConcurrentDifferentUsersCannotExceedInvitationUseLimit(): void
    {
        $token = 'use-limit-concurrent-token';
        $invitation = $this->createInvitation($token, maxUses: 1);
        $firstUserId = UserId::generate();
        $secondUserId = UserId::generate();
        $results = $this->runConcurrentJoins($token, $firstUserId, $secondUserId);

        sort($results);
        self::assertSame(['joined', 'limit'], $results);
        self::assertSame(1, $this->invitationUseCount($invitation));
        self::assertSame(1, $this->familyMemberCount($firstUserId) + $this->familyMemberCount($secondUserId));
    }

    /**
     * @return list<string>
     */
    private function runConcurrentJoins(string $token, UserId $firstUserId, UserId $secondUserId): array
    {
        $this->installInvitationUseDelayTrigger();
        $this->entityManager->getConnection()->close();

        try {
            $operations = new ConcurrentPostgreSqlOperations($this->database());
            $first = $this->joinOperation($token, $firstUserId);
            $second = $this->joinOperation($token, $secondUserId);
            $results = $operations->run($first, $second);
            $firstStatus = $results['first']['status'] ?? null;
            $secondStatus = $results['second']['status'] ?? null;

            if (!is_string($firstStatus) || !is_string($secondStatus)) {
                throw new RuntimeException('The concurrent join operations returned invalid results.');
            }

            return [$firstStatus, $secondStatus];
        } finally {
            $this->dropInvitationUseDelayTrigger();
        }
    }

    /**
     * @return callable(Connection, PostgreSqlOperationContext): array{status: string}
     */
    private function joinOperation(string $token, UserId $userId): callable
    {
        return static function (Connection $connection, PostgreSqlOperationContext $context) use ($token, $userId): array {
            $context->pauseAt('join-ready');
            /** @var MessageBusDispatcherInterface $dispatcher */
            $dispatcher = static::getContainer()->get(MessageBusDispatcherInterface::class);

            try {
                $result = $dispatcher->dispatchCommand(new JoinFamilyByInvitationCommand($token, $userId));
            } catch (InvitationLimitExceededException) {
                return ['status' => 'limit'];
            } catch (HandlerFailedException $exception) {
                foreach ($exception->getWrappedExceptions() as $wrappedException) {
                    if ($wrappedException instanceof InvitationLimitExceededException) {
                        return ['status' => 'limit'];
                    }
                }

                throw $exception;
            }

            if (!$result instanceof JoinFamilyByInvitationResult) {
                throw new RuntimeException('The join command returned an unexpected result.');
            }

            return ['status' => $result->alreadyMember ? 'already_member' : 'joined'];
        };
    }

    private function createInvitation(string $token, int $maxUses): Invitation
    {
        $invitation = Invitation::create(
            $this->family->getId(),
            UserId::generate(),
            $this->tokenHasher->hash($token),
            maxUses: $maxUses,
        );

        $this->entityManager->persist($invitation);
        $this->entityManager->flush();
        $this->entityManager->clear();

        return $invitation;
    }

    private function createUser(): UserId
    {
        $userId = UserId::generate();
        $this->entityManager->persist(User::create(random_int(100_000_000, 900_000_000), id: $userId));
        $this->entityManager->flush();
        $this->entityManager->clear();

        return $userId;
    }

    private function invitationUseCount(Invitation $invitation): int
    {
        return (int) $this->database()->connection()->fetchOne(
            'SELECT COUNT(*) FROM invitation_uses WHERE invitation_id = :invitationId',
            ['invitationId' => (string) $invitation->getId()],
        );
    }

    private function containsWrappedException(HandlerFailedException $exception, string $className): bool
    {
        foreach ($exception->getWrappedExceptions() as $wrappedException) {
            if ($wrappedException instanceof $className) {
                return true;
            }
        }

        return false;
    }

    private function familyMemberCount(UserId $userId): int
    {
        return (int) $this->database()->connection()->fetchOne(
            'SELECT COUNT(*) FROM family_members WHERE family_id = :familyId AND user_id = :userId',
            [
                'familyId' => (string) $this->family->getId(),
                'userId' => (string) $userId,
            ],
        );
    }

    private function installInvitationUseDelayTrigger(): void
    {
        $connection = $this->database()->connection();
        $connection->executeStatement(<<<'SQL'
            CREATE FUNCTION pause_invitation_use_insert() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM pg_sleep(0.25);
                RETURN NEW;
            END;
            $$
            SQL);
        $connection->executeStatement(
            'CREATE TRIGGER pause_invitation_use_insert BEFORE INSERT ON invitation_uses '
            . 'FOR EACH ROW EXECUTE FUNCTION pause_invitation_use_insert()',
        );
    }

    private function dropInvitationUseDelayTrigger(): void
    {
        $connection = $this->database()->connection();
        $connection->executeStatement('DROP TRIGGER IF EXISTS pause_invitation_use_insert ON invitation_uses');
        $connection->executeStatement('DROP FUNCTION IF EXISTS pause_invitation_use_insert()');
    }

    private function dispatcher(): MessageBusDispatcherInterface
    {
        /** @var MessageBusDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get(MessageBusDispatcherInterface::class);

        return $dispatcher;
    }
}
