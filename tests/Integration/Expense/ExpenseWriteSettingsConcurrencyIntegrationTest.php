<?php

declare(strict_types=1);

namespace App\Tests\Integration\Expense;

use App\Catalog\Domain\Entity\Category as CatalogCategory;
use App\Catalog\Domain\Entity\Store as CatalogStore;
use App\Catalog\Domain\ValueObject\StoreName;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\FamilyMemberId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Currency\Domain\ValueObject\ExchangeRateProvider;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Expense\Application\Command\AddExpenseCommand;
use App\Expense\Application\Command\AllocationItem;
use App\Expense\Application\Command\EditExpenseCommand;
use App\Expense\Domain\Entity\Expense;
use App\Expense\Domain\Exception\ExpenseConversionValidationError;
use App\Expense\Domain\Exception\InvalidExpenseConversionException;
use App\Family\Application\Command\DeactivateFamilyMemberCommand;
use App\Family\Domain\Entity\Family;
use App\Family\Domain\Entity\FamilyMember;
use App\Identity\Domain\Entity\User;
use App\Tests\Integration\PostgreSql\ConcurrentPostgreSqlOperations;
use App\Tests\Integration\PostgreSql\PostgreSqlIntegrationTestCase;
use App\Tests\Integration\PostgreSql\PostgreSqlOperationContext;
use App\Tests\Integration\PostgreSql\PostgreSqlTestDatabase;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;

final class ExpenseWriteSettingsConcurrencyIntegrationTest extends PostgreSqlIntegrationTestCase
{
    public function testSaveStartingAfterDeactivationCommitIsRejectedAfterMembershipPreflight(): void
    {
        $scenario = $this->createFamilyWithExpenseData();
        $this->entityManager()->getConnection()->close();
        $controllerDatabase = null;
        $controller = null;
        $addWaiting = false;
        $deactivationPaused = false;

        try {
            $results = (new ConcurrentPostgreSqlOperations($this->database()))->run(
                static function (Connection $connection, PostgreSqlOperationContext $context) use ($scenario): array {
                    $context->pauseAt('expense-save-ready');

                    return self::dispatchAdd(self::addCommand($scenario, '11.00', 'deactivation-race'));
                },
                static function (Connection $connection, PostgreSqlOperationContext $context) use ($scenario): array {
                    $context->pauseAt('deactivation-ready');
                    static::dispatcher()->dispatchCommand(new DeactivateFamilyMemberCommand(
                        $scenario['family_id'],
                        $scenario['member_id'],
                        $scenario['actor_id'],
                    ));

                    return ['status' => 'deactivated'];
                },
                function (int $workerIndex, string $name, callable $releaseWorker) use (
                    &$addWaiting,
                    &$deactivationPaused,
                    &$controllerDatabase,
                    &$controller,
                    $scenario,
                ): void {
                    if ($controller === null) {
                        $controllerDatabase = PostgreSqlTestDatabase::connect($this->database()->connectionUrl());
                        $controller = $controllerDatabase->connection();
                        $controller->beginTransaction();
                        $controller->executeStatement(
                            'LOCK TABLE command_executions IN SHARE ROW EXCLUSIVE MODE',
                        );
                    }

                    if ($workerIndex === 0) {
                        $releaseWorker(0);
                        $this->waitForActivity("wait_event_type = 'Lock' AND query ILIKE '%INSERT INTO command_executions%'");
                        $addWaiting = true;
                        if ($deactivationPaused) {
                            $releaseWorker(1);
                            $this->waitForMemberStatus($scenario['member_id'], 'inactive');
                            $controller->commit();
                        }

                        return;
                    }

                    $deactivationPaused = true;
                    if ($addWaiting) {
                        $releaseWorker(1);
                        $this->waitForMemberStatus($scenario['member_id'], 'inactive');
                        $controller->commit();
                    }
                },
            );
        } finally {
            $this->closeController($controller);
        }

        self::assertSame('rejected', $results['first']['status'] ?? null);
        self::assertSame('not_family_member', $results['first']['reason'] ?? null);
        self::assertSame('deactivated', $results['second']['status'] ?? null);
        self::assertSame(0, $this->expenseCount());
    }

    public function testDeactivationWaitsForExpenseSaveThatAlreadyHoldsTheFamilyLock(): void
    {
        $scenario = $this->createFamilyWithExpenseData();
        $this->entityManager()->getConnection()->close();
        $controllerDatabase = null;
        $controller = null;
        $saveWaiting = false;
        $deactivationPaused = false;

        try {
            $results = (new ConcurrentPostgreSqlOperations($this->database()))->run(
                static function (Connection $connection, PostgreSqlOperationContext $context) use ($scenario): array {
                    $context->pauseAt('expense-save-ready');

                    return self::dispatchAdd(self::addCommand($scenario, '11.00'));
                },
                static function (Connection $connection, PostgreSqlOperationContext $context) use ($scenario): array {
                    $context->pauseAt('deactivation-ready');
                    static::dispatcher()->dispatchCommand(new DeactivateFamilyMemberCommand(
                        $scenario['family_id'],
                        $scenario['member_id'],
                        $scenario['actor_id'],
                    ));

                    return ['status' => 'deactivated'];
                },
                function (int $workerIndex, string $name, callable $releaseWorker) use (
                    &$saveWaiting,
                    &$deactivationPaused,
                    &$controllerDatabase,
                    &$controller,
                ): void {
                    if ($controller === null) {
                        $controllerDatabase = PostgreSqlTestDatabase::connect($this->database()->connectionUrl());
                        $controller = $controllerDatabase->connection();
                        $controller->beginTransaction();
                        $controller->executeStatement('LOCK TABLE expenses IN SHARE ROW EXCLUSIVE MODE');
                    }

                    if ($workerIndex === 0) {
                        $releaseWorker(0);
                        $this->waitForActivity("wait_event_type = 'Lock' AND query ILIKE '%INSERT INTO expenses%'");
                        $saveWaiting = true;
                        if ($deactivationPaused) {
                            $releaseWorker(1);
                            $this->waitForActivity(
                                "wait_event_type = 'Lock' AND query ILIKE '%FOR NO KEY UPDATE%'",
                            );
                            $controller->commit();
                        }

                        return;
                    }

                    $deactivationPaused = true;
                    if ($saveWaiting) {
                        $releaseWorker(1);
                        $this->waitForActivity(
                            "wait_event_type = 'Lock' AND query ILIKE '%FOR NO KEY UPDATE%'",
                        );
                        $controller->commit();
                    }
                },
            );
        } finally {
            $this->closeController($controller);
        }

        self::assertSame('saved', $results['first']['status'] ?? null);
        self::assertSame('deactivated', $results['second']['status'] ?? null);
        self::assertSame(1, $this->expenseCount());
    }

    public function testAddAndEditRejectSettingsChangedWhileWaitingForTheFamilyLock(): void
    {
        $scenario = $this->createFamilyWithExpenseData();
        $initialExpense = static::dispatcher()->dispatchCommand(self::addCommand($scenario, '10.00'));
        if (!$initialExpense instanceof Expense) {
            throw new RuntimeException('The setup expense was not persisted.');
        }

        $addCommand = self::addCommand($scenario, '11.00');
        $editCommand = new EditExpenseCommand(
            expenseId: $initialExpense->getId(),
            familyId: $scenario['family_id'],
            userId: $scenario['expense_user_id'],
            storeId: $scenario['store_id'],
            amount: '12.00',
            currency: 'USD',
            allocations: [new AllocationItem($scenario['category_id'], '12.00')],
            purchaseDate: new DateTimeImmutable('2026-12-20T12:00:00+00:00'),
            expectedVersion: $initialExpense->getVersion(),
            reportingCurrency: CurrencyCode::fromString('USD'),
            expectedProvider: 'NBP',
            expectedTimezone: Timezone::fromString('UTC'),
        );
        $this->entityManager()->getConnection()->close();
        $controllerDatabase = null;
        $controller = null;
        $releasedWorkerCount = 0;

        try {
            $results = (new ConcurrentPostgreSqlOperations($this->database()))->run(
                static function (Connection $connection, PostgreSqlOperationContext $context) use ($addCommand): array {
                    $context->pauseAt('add-ready');

                    return self::dispatchAdd($addCommand);
                },
                static function (Connection $connection, PostgreSqlOperationContext $context) use ($editCommand): array {
                    $context->pauseAt('edit-ready');

                    try {
                        static::dispatcher()->dispatchCommand($editCommand);

                        return ['status' => 'saved'];
                    } catch (HandlerFailedException $exception) {
                        return self::settingsRejection($exception);
                    }
                },
                function (int $workerIndex, string $name, callable $releaseWorker) use (
                    &$controllerDatabase,
                    &$controller,
                    &$releasedWorkerCount,
                    $scenario,
                ): void {
                    if ($controller === null) {
                        $controllerDatabase = PostgreSqlTestDatabase::connect($this->database()->connectionUrl());
                        $controller = $controllerDatabase->connection();
                        $controller->beginTransaction();
                        $controller->executeStatement(
                            'UPDATE families SET reporting_currency = :currency, timezone = :timezone, '
                            . 'default_exchange_rate_provider = :provider WHERE id = :id',
                            [
                                'currency' => 'EUR',
                                'timezone' => 'Europe/Warsaw',
                                'provider' => 'ECB',
                                'id' => $scenario['family_id']->toRfc4122(),
                            ],
                        );
                    }

                    $releaseWorker($workerIndex);
                    $releasedWorkerCount++;
                    if ($releasedWorkerCount === 2) {
                        $this->waitForActivity(
                            "wait_event_type = 'Lock' AND query ILIKE '%FOR NO KEY UPDATE%'",
                            2,
                        );
                        $controller->commit();
                    }
                },
            );
        } finally {
            $this->closeController($controller);
        }

        self::assertSame('rejected', $results['first']['status'] ?? null);
        self::assertSame(ExpenseConversionValidationError::FAMILY_SETTINGS_CHANGED->value, $results['first']['reason'] ?? null);
        self::assertSame('rejected', $results['second']['status'] ?? null);
        self::assertSame(ExpenseConversionValidationError::FAMILY_SETTINGS_CHANGED->value, $results['second']['reason'] ?? null);
        self::assertSame(1, $this->expenseCount());
        self::assertSame('1000', (string) $this->database()->connection()->fetchOne('SELECT amount FROM expenses'));
    }

    /**
     * @return array{
     *     family_id: FamilyId,
     *     actor_id: UserId,
     *     expense_user_id: UserId,
     *     member_id: FamilyMemberId,
     *     store_id: StoreId,
     *     category_id: CategoryId,
     * }
     */
    private function createFamilyWithExpenseData(): array
    {
        $entityManager = $this->entityManager();
        $familyId = FamilyId::generate();
        $actorId = UserId::generate();
        $expenseUserId = UserId::generate();
        $family = Family::create(
            name: 'Expense write lock family',
            timezone: Timezone::fromString('UTC'),
            defaultExpenseCurrency: CurrencyCode::fromString('USD'),
            reportingCurrency: CurrencyCode::fromString('USD'),
            defaultExchangeRateProvider: ExchangeRateProvider::fromString('NBP'),
            creatorUserId: $actorId,
            id: $familyId,
        );
        $actorMember = FamilyMember::join($familyId, $actorId);
        $expenseMember = FamilyMember::join($familyId, $expenseUserId);
        $store = CatalogStore::create($familyId, StoreName::fromString('Expense lock market'), $actorId);
        $category = CatalogCategory::create($familyId, 'Expense lock category', $actorId);
        foreach ([
            $family,
            User::create(random_int(100_000_000, 900_000_000), id: $actorId),
            User::create(random_int(100_000_000, 900_000_000), id: $expenseUserId),
            $actorMember,
            $expenseMember,
            $store,
            $category,
        ] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();
        $entityManager->clear();

        return [
            'family_id' => $familyId,
            'actor_id' => $actorId,
            'expense_user_id' => $expenseUserId,
            'member_id' => $expenseMember->getId(),
            'store_id' => $store->getId(),
            'category_id' => $category->getId(),
        ];
    }

    /**
     * @param array{
     *     family_id: FamilyId,
     *     actor_id: UserId,
     *     expense_user_id: UserId,
     *     member_id: FamilyMemberId,
     *     store_id: StoreId,
     *     category_id: CategoryId,
     * } $scenario
     */
    private static function addCommand(array $scenario, string $amount, ?string $executionKey = null): AddExpenseCommand
    {
        return new AddExpenseCommand(
            familyId: $scenario['family_id'],
            userId: $scenario['expense_user_id'],
            storeId: $scenario['store_id'],
            amount: $amount,
            currency: 'USD',
            allocations: [new AllocationItem($scenario['category_id'], $amount)],
            purchaseDate: new DateTimeImmutable('2026-12-20T12:00:00+00:00'),
            expectedReportingCurrency: 'USD',
            expectedProvider: 'NBP',
            expectedTimezone: 'UTC',
            commandExecutionIdempotencyKey: $executionKey,
        );
    }

    /** @return array{status: string, reason?: string, expense_id?: string} */
    private static function dispatchAdd(AddExpenseCommand $command): array
    {
        try {
            $expense = static::dispatcher()->dispatchCommand($command);
        } catch (HandlerFailedException $exception) {
            return self::settingsRejection($exception);
        }
        if (!$expense instanceof Expense) {
            throw new RuntimeException('The expense save command returned an invalid result.');
        }

        return ['status' => 'saved', 'expense_id' => (string) $expense->getId()];
    }

    /** @return array{status: string, reason: string} */
    private static function settingsRejection(HandlerFailedException $exception): array
    {
        foreach ($exception->getWrappedExceptions() as $wrapped) {
            if ($wrapped instanceof InvalidExpenseConversionException) {
                return ['status' => 'rejected', 'reason' => $wrapped->reason->value];
            }
            if ($wrapped instanceof NotFamilyMemberException) {
                return ['status' => 'rejected', 'reason' => 'not_family_member'];
            }
        }

        throw $exception;
    }

    private function waitForActivity(string $condition, int $minimumCount = 1): void
    {
        $deadline = microtime(true) + 10.0;
        do {
            $count = (int) $this->database()->connection()->fetchOne(
                'SELECT COUNT(*) FROM pg_stat_activity WHERE datname = current_database() AND ' . $condition,
            );
            if ($count >= $minimumCount) {
                return;
            }

            usleep(10_000);
        } while (microtime(true) < $deadline);

        self::fail('Timed out waiting for the PostgreSQL expense-write lock barrier.');
    }

    private function waitForMemberStatus(FamilyMemberId $memberId, string $status): void
    {
        $deadline = microtime(true) + 10.0;
        do {
            if ($this->database()->connection()->fetchOne(
                'SELECT status FROM family_members WHERE id = :memberId',
                ['memberId' => (string) $memberId],
            ) === $status) {
                return;
            }

            usleep(10_000);
        } while (microtime(true) < $deadline);

        self::fail('Timed out waiting for the family-member status update.');
    }

    private function expenseCount(): int
    {
        return (int) $this->database()->connection()->fetchOne('SELECT COUNT(*) FROM expenses');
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

    private function closeController(?Connection $controller): void
    {
        if ($controller instanceof Connection && $controller->isTransactionActive()) {
            $controller->rollBack();
        }
        $controller?->close();
    }

}
