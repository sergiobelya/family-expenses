<?php

namespace App\Expense\Application\Command;

use App\Expense\Application\ExpenseAuthorizationService;
use App\Expense\Domain\Exception\ExpenseSaveAttemptConflictException;
use App\Expense\Domain\Repository\ExpenseSaveAttemptRepositoryInterface;
use DateTimeImmutable;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class FailExpenseSaveAttemptHandler
{
    public function __construct(
        private ExpenseAuthorizationService $authorization,
        private ExpenseSaveAttemptRepositoryInterface $attempts,
    ) {
    }

    public function __invoke(FailExpenseSaveAttemptCommand $command): void
    {
        $this->authorization->assertMember($command->familyId, $command->userId);
        $attempt = $this->attempts->findByIdempotencyKeyForUpdate($command->idempotencyKey, $command->familyId);
        if ($attempt === null) {
            return;
        }
        if (!$attempt->userId->equals($command->userId)) {
            throw new ExpenseSaveAttemptConflictException();
        }
        if ($attempt->isCompleted()) {
            throw new ExpenseSaveAttemptConflictException();
        }
        if ($attempt->isPending()) {
            $attempt->markFailed(new DateTimeImmutable());
            $this->attempts->save($attempt);
        }
    }
}
