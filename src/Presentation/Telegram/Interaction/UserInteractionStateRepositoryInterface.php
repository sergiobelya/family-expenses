<?php

namespace App\Presentation\Telegram\Interaction;

interface UserInteractionStateRepositoryInterface
{
    public function get(int $telegramUserId): ?UserInteractionState;

    public function set(UserInteractionState $state, ?int $ttl = null): void;

    public function clear(int $telegramUserId): void;
}
