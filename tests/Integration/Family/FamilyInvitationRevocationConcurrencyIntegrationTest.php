<?php

declare(strict_types=1);

namespace App\Tests\Integration\Family;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\FamilyMemberId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Application\Command\CreateInvitationCommand;
use App\Family\Application\Command\DeactivateFamilyMemberCommand;
use App\Family\Application\Command\JoinFamilyByInvitationCommand;
use App\Family\Application\Security\InvitationTokenHasher;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Entity\FamilyMember;
use App\Family\Domain\Entity\Invitation;
use App\Family\Domain\Exception\InvitationRevokedException;
use App\Identity\Domain\Entity\User;
use App\Tests\Integration\PostgreSql\ConcurrentPostgreSqlOperations;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use App\Tests\Integration\PostgreSql\PostgreSqlOperationContext;
use App\Tests\Integration\PostgreSql\PostgreSqlTestDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;

final class FamilyInvitationRevocationConcurrencyIntegrationTest extends PostgreSqlIntegrationTestCase
{
    public function testInvitationCreationRacingDeactivationCannotCommitAnActiveInvitationAfterward(): void
    {
        [$family, $actorId, $deactivatedUserId, $deactivatedMemberId] = $this->createFamilyWithTwoMembers();
        $controllerDatabase = null;
        $controller = null;
        $this->entityManager()->getConnection()->close();

        try {
            $create = static function (Connection $connection, PostgreSqlOperationContext $context) use (
                $family,
                $deactivatedUserId,
            ): array {
                $context->pauseAt('create-ready');
                static::dispatcher()->dispatchCommand(new CreateInvitationCommand(
                    $family->getId(),
                    $deactivatedUserId,
                    maxUses: 1,
                ));

                return ['status' => 'created'];
            };
            $deactivate = $this->deactivationOperation($family->getId(), $deactivatedMemberId, $actorId);
            $deactivationPaused = false;
            $insertWaiting = false;

            $results = (new ConcurrentPostgreSqlOperations($this->database()))->run(
                $create,
                $deactivate,
                function (int $workerIndex, string $name, callable $releaseWorker) use (
                    &$deactivationPaused,
                    &$insertWaiting,
                    $family,
                    $deactivatedMemberId,
                    &$controllerDatabase,
                    &$controller,
                ): void {
                    if ($controller === null) {
                        $controllerDatabase = PostgreSqlTestDatabase::connect($this->database()->connectionUrl());
                        $controller = $controllerDatabase->connection();
                        $controller->beginTransaction();
                        $controller->executeStatement('LOCK TABLE invitations IN SHARE ROW EXCLUSIVE MODE');
                    }

                    if ($workerIndex === 0) {
                        $releaseWorker(0);
                        $this->waitForActivity(
                            "wait_event_type = 'Lock' AND query ILIKE '%INSERT INTO invitations%'",
                        );
                        $insertWaiting = true;
                    } else {
                        $deactivationPaused = true;
                    }

                    if ($deactivationPaused && $insertWaiting) {
                        $releaseWorker(1);
                        $this->waitForDeactivationProgress($family->getId(), $deactivatedMemberId);
                        $controller->commit();
                    }
                },
            );
        } finally {
            if ($controller instanceof Connection && $controller->isTransactionActive()) {
                $controller->rollBack();
            }
            $controller?->close();
        }

        self::assertSame('created', $results['first']['status'] ?? null);
        self::assertSame('deactivated', $results['second']['status'] ?? null);
        self::assertSame(0, $this->activeInvitationCount($family->getId()));
    }

    public function testJoinAndDeactivationUseFamilyThenInvitationLockOrderWithoutDeadlock(): void
    {
        [$family, $actorId, $deactivatedUserId, $deactivatedMemberId] = $this->createFamilyWithTwoMembers();
        $token = 'join-racing-deactivation-token';
        $invitation = Invitation::create(
            $family->getId(),
            $deactivatedUserId,
            (new InvitationTokenHasher())->hash($token),
            maxUses: 1,
        );
        $joinerId = UserId::generate();
        $this->persistUsers($joinerId);
        $this->entityManager()->persist($invitation);
        $this->entityManager()->flush();
        $this->entityManager()->clear();

        $controllerDatabase = null;
        $controller = null;
        $this->entityManager()->getConnection()->close();

        try {
            $deactivate = $this->deactivationOperation($family->getId(), $deactivatedMemberId, $actorId);
            $join = static function (Connection $connection, PostgreSqlOperationContext $context) use ($token, $joinerId): array {
                $context->pauseAt('join-ready');

                try {
                    static::dispatcher()->dispatchCommand(new JoinFamilyByInvitationCommand($token, $joinerId));
                } catch (HandlerFailedException $exception) {
                    if (self::hasWrappedException($exception, InvitationRevokedException::class)) {
                        return ['status' => 'revoked'];
                    }

                    throw $exception;
                }

                return ['status' => 'joined'];
            };
            $deactivationPaused = false;
            $joinPaused = false;
            $results = (new ConcurrentPostgreSqlOperations($this->database()))->run(
                $deactivate,
                $join,
                function (int $workerIndex, string $name, callable $releaseWorker) use (
                    &$deactivationPaused,
                    &$joinPaused,
                    &$controllerDatabase,
                    &$controller,
                    $family,
                ): void {
                    if ($controller === null) {
                        $controllerDatabase = PostgreSqlTestDatabase::connect($this->database()->connectionUrl());
                        $controller = $controllerDatabase->connection();
                        $controller->beginTransaction();
                        $controller->fetchOne(
                            'SELECT id FROM families WHERE id = :id FOR NO KEY UPDATE',
                            ['id' => (string) $family->getId()],
                        );
                    }

                    if ($workerIndex === 0) {
                        $deactivationPaused = true;
                        $releaseWorker(0);
                        $this->waitForActivity("wait_event_type = 'Lock' AND query ILIKE '%FOR NO KEY UPDATE%'");
                    } else {
                        $joinPaused = true;
                    }

                    if ($deactivationPaused && $joinPaused) {
                        $releaseWorker(1);
                        $this->waitForActivity("wait_event_type = 'Lock' AND query ILIKE '%FOR NO KEY UPDATE%'", 2);
                        $controller->commit();
                    }
                },
            );
        } finally {
            if ($controller instanceof Connection && $controller->isTransactionActive()) {
                $controller->rollBack();
            }
            $controller?->close();
        }

        self::assertSame('deactivated', $results['first']['status'] ?? null);
        self::assertSame('revoked', $results['second']['status'] ?? null);
        self::assertSame(0, $this->invitationUseCount($invitation));
    }

    /** @return array{Family, UserId, UserId, FamilyMemberId} */
    private function createFamilyWithTwoMembers(): array
    {
        $family = $this->createFamily();
        $actorId = UserId::generate();
        $deactivatedMemberId = UserId::generate();
        $this->persistUsers($actorId, $deactivatedMemberId);
        $member = FamilyMember::join($family->getId(), $deactivatedMemberId);
        $this->entityManager()->persist($family);
        $this->entityManager()->persist(FamilyMember::join($family->getId(), $actorId));
        $this->entityManager()->persist($member);
        $this->entityManager()->flush();
        $this->entityManager()->clear();

        return [$family, $actorId, $deactivatedMemberId, $member->getId()];
    }

    private function createFamily(): Family
    {
        return Family::create(
            'Invitation concurrency family',
            new Timezone('UTC'),
            new CurrencyCode('USD'),
            new CurrencyCode('USD'),
        );
    }

    private function persistUsers(UserId ...$userIds): void
    {
        foreach ($userIds as $userId) {
            $this->entityManager()->persist(User::create(random_int(100_000_000, 900_000_000), id: $userId));
        }
    }

    private function deactivationOperation(
        FamilyId $familyId,
        FamilyMemberId $memberId,
        UserId $actorId,
    ): callable {
        return static function (Connection $connection, PostgreSqlOperationContext $context) use (
            $familyId,
            $memberId,
            $actorId,
        ): array {
            $context->pauseAt('deactivation-ready');
            static::dispatcher()->dispatchCommand(new DeactivateFamilyMemberCommand($familyId, $memberId, $actorId));

            return ['status' => 'deactivated'];
        };
    }

    private function waitForActivity(string $condition, int $minimumCount = 1): void
    {
        $deadline = microtime(true) + 10.0;
        $activity = [];
        do {
            $count = (int) $this->database()->connection()->fetchOne(
                'SELECT COUNT(*) FROM pg_stat_activity WHERE datname = current_database() AND ' . $condition,
            );
            if ($count >= $minimumCount) {
                return;
            }

            $activity = $this->database()->connection()->fetchAllAssociative(
                'SELECT state, wait_event_type, wait_event, query FROM pg_stat_activity WHERE datname = current_database()',
            );
            usleep(10_000);
        } while (microtime(true) < $deadline);

        $activityJson = json_encode($activity);
        self::fail(
            'Timed out waiting for the PostgreSQL concurrency barrier: '
            . ($activityJson === false ? 'unavailable' : $activityJson),
        );
    }

    private function waitForDeactivationProgress(FamilyId $familyId, FamilyMemberId $memberId): void
    {
        $deadline = microtime(true) + 10.0;
        do {
            $memberStatus = $this->database()->connection()->fetchOne(
                'SELECT status FROM family_members WHERE family_id = :familyId AND id = :memberId',
                ['familyId' => (string) $familyId, 'memberId' => (string) $memberId],
            );
            if ($memberStatus === 'inactive') {
                return;
            }

            $familyLockWaitCount = (int) $this->database()->connection()->fetchOne(
                "SELECT COUNT(*) FROM pg_stat_activity WHERE datname = current_database() "
                . "AND wait_event_type = 'Lock' AND query ILIKE '%FOR NO KEY UPDATE%'",
            );
            if ($familyLockWaitCount > 0) {
                return;
            }

            usleep(10_000);
        } while (microtime(true) < $deadline);

        self::fail('Timed out waiting for deactivation to commit or block on the family lock.');
    }

    private function activeInvitationCount(FamilyId $familyId): int
    {
        return (int) $this->database()->connection()->fetchOne(
            'SELECT COUNT(*) FROM invitations WHERE family_id = :familyId AND revoked_at IS NULL AND expires_at > CURRENT_TIMESTAMP',
            ['familyId' => (string) $familyId],
        );
    }

    private function invitationUseCount(Invitation $invitation): int
    {
        return (int) $this->database()->connection()->fetchOne(
            'SELECT COUNT(*) FROM invitation_uses WHERE invitation_id = :invitationId',
            ['invitationId' => (string) $invitation->getId()],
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

    private static function dispatcher(): MessageBusDispatcherInterface
    {
        /** @var MessageBusDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get(MessageBusDispatcherInterface::class);

        return $dispatcher;
    }

    private static function hasWrappedException(HandlerFailedException $exception, string $className): bool
    {
        foreach ($exception->getWrappedExceptions() as $wrappedException) {
            if ($wrappedException instanceof $className) {
                return true;
            }
        }

        return false;
    }
}
