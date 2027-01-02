<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\Command\AddExpenseCommand;
use App\Expense\Application\Command\PrepareExpenseSaveAttemptCommand;
use LogicException;

final readonly class ExpenseDraftSaveCommandDispatcher
{
    public function __construct(private MessageBusDispatcherInterface $messageBus) {}

    public function prepare(AddExpenseCommand $command): void
    {
        $idempotencyKey = $command->idempotencyKey
            ?? throw new LogicException('An expense save attempt requires an idempotency key.');
        $this->messageBus->dispatchCommand(new PrepareExpenseSaveAttemptCommand(
            familyId: $command->familyId,
            userId: $command->userId,
            storeId: $command->storeId,
            amount: $command->amount,
            currency: $command->currency,
            allocations: $command->allocations,
            purchaseDate: $command->purchaseDate,
            idempotencyKey: $idempotencyKey,
            expectedReportingCurrency: $command->expectedReportingCurrency,
            expectedProvider: $command->expectedProvider,
            expectedTimezone: $command->expectedTimezone,
            conversion: $command->conversion,
            saveWithoutConversion: $command->saveWithoutConversion,
            conversionRequestedProvider: $command->conversionRequestedProvider,
        ));
    }

    public function dispatch(AddExpenseCommand $command): void
    {
        $this->messageBus->dispatchCommand($command);
    }
}
