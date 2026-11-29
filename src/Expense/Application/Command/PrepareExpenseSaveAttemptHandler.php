<?php

namespace App\Expense\Application\Command;

use App\Expense\Application\ExpenseAuthorizationService;
use App\Expense\Domain\Entity\ExpenseSaveAttempt;
use App\Expense\Domain\Exception\ExpenseSaveAttemptConflictException;
use App\Expense\Domain\Repository\ExpenseSaveAttemptRepositoryInterface;
use App\Expense\Domain\ValueObject\ExpenseSaveAttemptId;
use DateTimeImmutable;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class PrepareExpenseSaveAttemptHandler
{
    public function __construct(
        private ExpenseAuthorizationService $authorization,
        private ExpenseSaveAttemptRepositoryInterface $attempts,
    ) {
    }

    public function __invoke(PrepareExpenseSaveAttemptCommand $command): void
    {
        $this->authorization->assertMember($command->familyId, $command->userId);
        $existing = $this->attempts->findByIdempotencyKey($command->idempotencyKey, $command->familyId);
        if ($existing !== null) {
            if (!$existing->userId->equals($command->userId)) {
                throw new ExpenseSaveAttemptConflictException();
            }
            if ($existing->isFailed()) {
                $existing->prepareRetry($command->snapshot());
                $this->attempts->save($existing);
                return;
            }
            if ($existing->snapshot !== $command->snapshot()) {
                throw new ExpenseSaveAttemptConflictException();
            }
            return;
        }

        $this->attempts->save(ExpenseSaveAttempt::pending(
            ExpenseSaveAttemptId::generate(),
            $command->userId,
            $command->familyId,
            $command->idempotencyKey,
            new DateTimeImmutable(),
            $command->snapshot(),
        ));
    }
}
