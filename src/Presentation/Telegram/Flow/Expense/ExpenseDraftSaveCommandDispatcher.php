<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\Command\AddExpenseCommand;
use App\Expense\Application\Command\AllocationItem;
use App\Expense\Application\Command\PrepareExpenseSaveAttemptCommand;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;

final readonly class ExpenseDraftSaveCommandDispatcher
{
    public function __construct(private MessageBusDispatcherInterface $messageBus) {}

    public function prepare(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        ExpenseDraftSaveChoice $choice,
    ): void {
        $data = $this->requiredDraftFields($session);
        $this->messageBus->dispatchCommand(new PrepareExpenseSaveAttemptCommand(
            familyId: $context->activeFamily->familyId,
            userId: $context->user->getId(),
            storeId: $data->storeId,
            amount: $data->amount,
            currency: $data->currency,
            allocations: $this->allocations($data->categoryAllocations),
            purchaseDate: $data->purchaseDate,
            idempotencyKey: $session->draft->idempotencyKey,
            conversion: $choice->conversion,
            saveWithoutConversion: $choice->saveWithoutConversion,
            conversionRequestedProvider: $choice->requestedProvider,
        ));
    }

    public function dispatch(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        ExpenseDraftSaveChoice $choice,
    ): void {
        $data = $this->requiredDraftFields($session);
        $this->messageBus->dispatchCommand(new AddExpenseCommand(
            familyId: $context->activeFamily->familyId,
            userId: $context->user->getId(),
            storeId: $data->storeId,
            amount: $data->amount,
            currency: $data->currency,
            allocations: $this->allocations($data->categoryAllocations),
            purchaseDate: $data->purchaseDate,
            idempotencyKey: $session->draft->idempotencyKey,
            conversion: $choice->conversion,
            saveWithoutConversion: $choice->saveWithoutConversion,
            conversionRequestedProvider: $choice->requestedProvider,
        ));
    }

    private function requiredDraftFields(ExpenseDraftSession $session): ExpenseDraftSaveData
    {
        $draft = $session->draft;
        if ($draft->storeId === null || $draft->amount === null || $draft->currency === null || $draft->purchaseDate === null) {
            throw new \LogicException('An incomplete expense draft cannot be dispatched for saving.');
        }

        return new ExpenseDraftSaveData(
            $draft->storeId,
            $draft->amount,
            $draft->currency,
            $draft->purchaseDate,
            $draft->categoryAllocations,
        );
    }

    /**
     * @param list<ExpenseAllocationData> $categoryAllocations
     * @return list<AllocationItem>
     */
    private function allocations(array $categoryAllocations): array
    {
        $allocations = [];
        foreach ($categoryAllocations as $item) {
            $allocations[] = new AllocationItem($item->categoryId, $item->amount);
        }

        return $allocations;
    }
}
