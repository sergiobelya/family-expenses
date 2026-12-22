<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseReports;

use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\Interaction\UserInteractionStateRepositoryInterface;
use ArrayObject;

final class InMemoryUserInteractionStateRepository implements UserInteractionStateRepositoryInterface
{
    /** @var ArrayObject<int, int> */
    private ArrayObject $readUserIds;

    private ?UserInteractionState $state;

    public function __construct(?UserInteractionState $state)
    {
        $this->state = $state;
        $this->readUserIds = new ArrayObject();
    }

    #[\Override]
    public function get(int $telegramUserId): ?UserInteractionState
    {
        $this->readUserIds->append($telegramUserId);

        return $this->state;
    }

    #[\Override]
    public function set(UserInteractionState $state, ?int $ttl = null): void
    {
        $this->state = $state;
    }

    #[\Override]
    public function clear(int $telegramUserId): void
    {
        if ($this->state?->telegramUserId === $telegramUserId) {
            $this->state = null;
        }
    }

    /** @return array<int, int> */
    public function readUserIds(): array
    {
        return $this->readUserIds->getArrayCopy();
    }
}
