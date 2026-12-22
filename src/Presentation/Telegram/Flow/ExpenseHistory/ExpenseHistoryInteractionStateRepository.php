<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Presentation\Telegram\Interaction\UserInteractionStateRepositoryInterface;

final readonly class ExpenseHistoryInteractionStateRepository
{
    public function __construct(
        private UserInteractionStateRepositoryInterface $stateRepository,
    ) {}

    public function get(int $telegramUserId): ?ExpenseHistoryInteractionState
    {
        $storedState = $this->stateRepository->get($telegramUserId);
        if ($storedState === null || $storedState->flow !== ExpenseHistoryInteractionState::FLOW) {
            return null;
        }

        return ExpenseHistoryInteractionState::fromUserState($storedState);
    }

    public function save(int $telegramUserId, ExpenseHistoryInteractionState $state): void
    {
        $this->stateRepository->set($state->toUserState($telegramUserId));
    }

    public function belongsToAnotherFlow(int $telegramUserId): bool
    {
        $storedState = $this->stateRepository->get($telegramUserId);

        return $storedState !== null && $storedState->flow !== ExpenseHistoryInteractionState::FLOW;
    }
}
