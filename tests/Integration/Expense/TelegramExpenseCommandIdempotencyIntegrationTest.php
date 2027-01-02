<?php

declare(strict_types=1);

namespace App\Tests\Integration\Expense;

use App\Catalog\Domain\Entity\Category as CatalogCategory;
use App\Catalog\Domain\Entity\Store as CatalogStore;
use App\Catalog\Domain\ValueObject\StoreName;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\Command\AddExpenseCommand;
use App\Expense\Application\Command\AllocationItem;
use App\Expense\Domain\Entity\Expense;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Entity\FamilyMember;
use App\Identity\Domain\Entity\User;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

final class TelegramExpenseCommandIdempotencyIntegrationTest extends PostgreSqlIntegrationTestCase
{
    public function testRepeatedExpenseSaveRedeliveryCreatesOnlyOneExpense(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $store = CatalogStore::create($familyId, StoreName::fromString('Idempotent Market'), $userId);
        $category = CatalogCategory::create($familyId, 'Idempotent Groceries', $userId);
        $entityManager = $this->entityManager();
        $entityManager->persist(User::create(234567890, id: $userId));
        $entityManager->persist(Family::create(
            name: 'Expense idempotency family',
            timezone: Timezone::fromString('UTC'),
            defaultExpenseCurrency: CurrencyCode::fromString('USD'),
            reportingCurrency: CurrencyCode::fromString('USD'),
            creatorUserId: $userId,
            id: $familyId,
        ));
        $entityManager->persist(FamilyMember::join($familyId, $userId));
        $entityManager->persist($store);
        $entityManager->persist($category);
        $entityManager->flush();
        $entityManager->clear();

        $command = new AddExpenseCommand(
            familyId: $familyId,
            userId: $userId,
            storeId: $store->getId(),
            amount: '12.34',
            currency: 'USD',
            allocations: [new AllocationItem($category->getId(), '12.34')],
            purchaseDate: new DateTimeImmutable('2026-12-20T12:00:00+00:00'),
            expectedReportingCurrency: 'USD',
            expectedProvider: null,
            expectedTimezone: 'UTC',
            commandExecutionIdempotencyKey: 'telegram-update:2002:expense.add',
        );
        /** @var MessageBusDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get(MessageBusDispatcherInterface::class);

        $first = $dispatcher->dispatchCommand($command);
        $redelivered = $dispatcher->dispatchCommand($command);

        self::assertInstanceOf(Expense::class, $first);
        self::assertInstanceOf(Expense::class, $redelivered);
        self::assertTrue($first->getId()->equals($redelivered->getId()));
        self::assertSame(1, (int) $this->database()->connection()->fetchOne('SELECT COUNT(*) FROM expenses'));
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
