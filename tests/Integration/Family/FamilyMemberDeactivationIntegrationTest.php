<?php

declare(strict_types=1);

namespace App\Tests\Integration\Family;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Entity\FamilyMember;
use App\Family\Domain\Enum\FamilyMemberStatus;
use App\Family\Infrastructure\Persistence\Doctrine\Repository\FamilyMemberRepository;
use App\Family\Infrastructure\Persistence\Doctrine\Repository\FamilyRepository;
use App\Identity\Domain\Entity\User;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use App\Tests\Integration\PostgreSql\PostgreSqlTestDatabase;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

final class FamilyMemberDeactivationIntegrationTest extends PostgreSqlIntegrationTestCase
{
    public function testInactiveMembershipIsExcludedFromActiveFamilyQueriesButRetainedInDatabase(): void
    {
        $entityManager = $this->entityManager();
        $family = Family::create('Membership integration family', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $activeUser = new User(781001);
        $inactiveUser = new User(781002);
        $activeMember = FamilyMember::join($family->getId(), $activeUser->getId());
        $inactiveMember = FamilyMember::join(
            familyId: $family->getId(),
            userId: $inactiveUser->getId(),
        );
        $inactiveMember->deactivate($activeUser->getId());

        foreach ([$family, $activeUser, $inactiveUser, $activeMember, $inactiveMember] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();
        $entityManager->clear();

        $repository = new FamilyMemberRepository($entityManager, $entityManager->getConnection());
        $inactiveMembership = $repository->findByFamilyAndUserIncludingInactive($family->getId(), $inactiveUser->getId());
        self::assertNotNull($inactiveMembership);
        self::assertSame(FamilyMemberStatus::INACTIVE, $inactiveMembership->getStatus());
        self::assertFalse($repository->isMember($family->getId(), $inactiveUser->getId()));
        self::assertNull($repository->findByFamilyAndUser($family->getId(), $inactiveUser->getId()));
        self::assertCount(1, $repository->findByFamilyId($family->getId()));
        self::assertCount(0, $repository->findByUserId($inactiveUser->getId()));
        self::assertSame(1, $repository->countActiveByFamily($family->getId()));
        self::assertSame(2, (int) $entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM family_members WHERE family_id = :familyId',
            ['familyId' => $family->getId()->toRfc4122()],
        ));

        $inactiveMembership->reactivate(now: new \DateTimeImmutable('2026-02-01T00:00:00+00:00'));
        $repository->save($inactiveMembership);
        $entityManager->flush();

        self::assertTrue($repository->isMember($family->getId(), $inactiveUser->getId()));
        self::assertSame(2, $repository->countActiveByFamily($family->getId()));
    }

    public function testMembershipMutationLockSerializesConcurrentTransactions(): void
    {
        $entityManager = $this->entityManager();
        $family = Family::create('Membership lock integration family', new Timezone('UTC'), new CurrencyCode('USD'), new CurrencyCode('USD'));
        $entityManager->persist($family);
        $entityManager->flush();

        $connection = $entityManager->getConnection();
        $familyRepository = new FamilyRepository($entityManager, $connection);
        $connection->beginTransaction();
        $concurrentDatabase = PostgreSqlTestDatabase::connect($this->database()->connectionUrl());
        $concurrentConnection = $concurrentDatabase->connection();

        try {
            self::assertTrue($familyRepository->lockForMembershipMutation($family->getId()));
            $concurrentConnection->beginTransaction();
            $concurrentConnection->executeStatement("SET LOCAL lock_timeout = '100ms'");
            try {
                $concurrentConnection->fetchOne(
                    'SELECT id FROM families WHERE id = :id FOR NO KEY UPDATE',
                    ['id' => $family->getId()->toRfc4122()],
                );
                self::fail('Concurrent membership mutation should wait for the family lock.');
            } catch (DriverException $exception) {
                self::assertSame('55P03', $exception->getSQLState());
            } finally {
                if ($concurrentConnection->isTransactionActive()) {
                    $concurrentConnection->rollBack();
                }
            }
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $concurrentConnection->close();
        }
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
