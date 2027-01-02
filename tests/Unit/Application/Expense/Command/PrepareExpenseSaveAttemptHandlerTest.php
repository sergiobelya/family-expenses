<?php

namespace App\Tests\Unit\Application\Expense\Command;

use App\Core\Domain\Repository\FamilyMembershipInterface;
use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\Command\AllocationItem;
use App\Expense\Application\Command\PrepareExpenseSaveAttemptCommand;
use App\Expense\Application\Command\PrepareExpenseSaveAttemptHandler;
use App\Expense\Application\ExpenseAuthorizationService;
use App\Expense\Domain\Entity\ExpenseSaveAttempt;
use App\Expense\Domain\Exception\ExpenseSaveAttemptConflictException;
use App\Expense\Domain\Repository\ExpenseSaveAttemptRepositoryInterface;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PrepareExpenseSaveAttemptHandler::class)]
final class PrepareExpenseSaveAttemptHandlerTest extends TestCase
{
    public function testItPersistsSnapshotBeforeExpenseCommandRuns(): void
    {
        [$command, $handler, $attempts] = $this->fixture();
        $attempts->expects(self::once())
            ->method('findByIdempotencyKey')
            ->with($command->idempotencyKey, $command->familyId)
            ->willReturn(null);
        $attempts->expects(self::once())
            ->method('save')
            ->with(self::callback(static function (ExpenseSaveAttempt $attempt) use ($command): bool {
                self::assertTrue($attempt->isPending());
                self::assertSame($command->snapshot(), $attempt->snapshot);
                return true;
            }));

        $handler($command);
    }

    public function testItRejectsReusingAKeyWithDifferentExpenseData(): void
    {
        [$command, $handler, $attempts] = $this->fixture();
        $existing = ExpenseSaveAttempt::pending(
            \App\Expense\Domain\ValueObject\ExpenseSaveAttemptId::generate(),
            $command->userId,
            $command->familyId,
            $command->idempotencyKey,
            new DateTimeImmutable(),
            ['amount' => '1.00'],
        );
        $attempts->method('findByIdempotencyKey')->willReturn($existing);
        $attempts->expects(self::never())->method('save');

        $this->expectException(ExpenseSaveAttemptConflictException::class);
        $handler($command);
    }

    public function testItKeepsTheExistingPendingSnapshotForAnIdempotentPrepareRetry(): void
    {
        [$command, $handler, $attempts] = $this->fixture();
        $existing = ExpenseSaveAttempt::pending(
            \App\Expense\Domain\ValueObject\ExpenseSaveAttemptId::generate(),
            $command->userId,
            $command->familyId,
            $command->idempotencyKey,
            new DateTimeImmutable(),
            $command->snapshot(),
        );
        $attempts->method('findByIdempotencyKey')->willReturn($existing);
        $attempts->expects(self::never())->method('save');

        $handler($command);
    }

    /** @return array{PrepareExpenseSaveAttemptCommand, PrepareExpenseSaveAttemptHandler, ExpenseSaveAttemptRepositoryInterface&\PHPUnit\Framework\MockObject\MockObject} */
    private function fixture(): array
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $membership = $this->createMock(FamilyMembershipInterface::class);
        $membership->method('isMember')->with($familyId, $userId)->willReturn(true);
        $attempts = $this->createMock(ExpenseSaveAttemptRepositoryInterface::class);
        $handler = new PrepareExpenseSaveAttemptHandler(new ExpenseAuthorizationService($membership), $attempts);
        $command = new PrepareExpenseSaveAttemptCommand(
            $familyId,
            $userId,
            StoreId::generate(),
            '12.30',
            'PLN',
            [new AllocationItem(CategoryId::generate(), '12.30')],
            new DateTimeImmutable('2026-11-29'),
            bin2hex(random_bytes(16)),
            'PLN',
            null,
            'UTC',
        );

        return [$command, $handler, $attempts];
    }
}
