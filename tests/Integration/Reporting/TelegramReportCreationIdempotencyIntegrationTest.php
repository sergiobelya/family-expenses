<?php

declare(strict_types=1);

namespace App\Tests\Integration\Reporting;

use App\Core\Application\CommandExecution\CommandExecutionConflictException;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Entity\FamilyMember;
use App\Identity\Domain\Entity\User;
use App\Reporting\Application\Api\ExpenseReportServiceInterface;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationResult;
use App\Reporting\Domain\Entity\ExpenseReport;
use App\Reporting\Domain\Repository\ExpenseReportRepositoryInterface;
use App\Reporting\Domain\ValueObject\ExpenseReportPeriod;
use App\Reporting\Domain\ValueObject\ExpenseReportSettings;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

final class TelegramReportCreationIdempotencyIntegrationTest extends PostgreSqlIntegrationTestCase
{
    public function testRepeatedReportCreationReturnsTheCommittedDraft(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $entityManager = $this->entityManager();
        $entityManager->persist(User::create(123456789, id: $userId));
        $entityManager->persist(Family::create(
            name: 'Report idempotency family',
            timezone: Timezone::fromString('UTC'),
            defaultExpenseCurrency: CurrencyCode::fromString('USD'),
            reportingCurrency: CurrencyCode::fromString('USD'),
            creatorUserId: $userId,
            id: $familyId,
        ));
        $entityManager->persist(FamilyMember::join($familyId, $userId));
        $entityManager->flush();
        $entityManager->clear();

        /** @var ExpenseReportServiceInterface $service */
        $service = static::getContainer()->get(ExpenseReportServiceInterface::class);
        $first = $service->create(
            $familyId,
            $userId,
            new DateTimeImmutable('2026-12-01T00:00:00+00:00'),
            new DateTimeImmutable('2026-12-31T23:59:59+00:00'),
            ReportTimeGrouping::DAY,
            idempotencyKey: 'telegram-update:2001:reports.create',
        );
        $redelivered = $service->create(
            $familyId,
            $userId,
            new DateTimeImmutable('2026-12-01T00:00:00+00:00'),
            new DateTimeImmutable('2026-12-31T23:59:59+00:00'),
            ReportTimeGrouping::DAY,
            idempotencyKey: 'telegram-update:2001:reports.create',
        );

        self::assertTrue($first->id->equals($redelivered->id));
        self::assertSame('2026-12-01', $redelivered->periodStart->format('Y-m-d'));
        self::assertSame(1, (int) $this->database()->connection()->fetchOne('SELECT COUNT(*) FROM expense_reports'));
    }

    public function testCreateFromKeyRejectsARequestWithAnotherSourceRevision(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $now = new DateTimeImmutable('2026-12-20T12:00:00+00:00');
        $entityManager = $this->entityManager();
        $entityManager->persist(User::create(456789012, id: $userId));
        $entityManager->persist(Family::create(
            name: 'Report copy idempotency family',
            timezone: Timezone::fromString('UTC'),
            defaultExpenseCurrency: CurrencyCode::fromString('USD'),
            reportingCurrency: CurrencyCode::fromString('USD'),
            creatorUserId: $userId,
            id: $familyId,
        ));
        $entityManager->persist(FamilyMember::join($familyId, $userId));
        $entityManager->flush();
        $entityManager->clear();

        /** @var ExpenseReportRepositoryInterface $reports */
        $reports = static::getContainer()->get(ExpenseReportRepositoryInterface::class);
        $source = ExpenseReport::create(
            $familyId,
            $userId,
            new ExpenseReportSettings(
                new ExpenseReportPeriod('2026-12-01', '2026-12-31'),
                CurrencyCode::fromString('USD'),
                Timezone::fromString('UTC'),
                null,
                ReportTimeGrouping::DAY,
                false,
                false,
            ),
            $now,
        );
        $reports->create($source);
        $source->startGeneration($now->modify('+1 second'));
        self::assertTrue($reports->save($source, 1));
        $source->markGenerated(new ExpenseReportCalculationResult(
            $source->getSettings()->calculationSettings(),
            MoneyAmount::fromMinorUnitsAllowZero(
                '0',
                CurrencyCode::fromString('USD'),
            ),
            0,
            0,
            [],
            [],
        ), $now->modify('+2 seconds'));
        self::assertTrue($reports->save($source, 2));

        /** @var ExpenseReportServiceInterface $service */
        $service = static::getContainer()->get(ExpenseReportServiceInterface::class);
        $idempotencyKey = 'telegram-update:2003:reports.create_from';
        $service->createFrom($source->getId(), $familyId, $userId, $source->getRevision(), $idempotencyKey);

        $this->expectException(CommandExecutionConflictException::class);
        $service->createFrom($source->getId(), $familyId, $userId, $source->getRevision() + 1, $idempotencyKey);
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
