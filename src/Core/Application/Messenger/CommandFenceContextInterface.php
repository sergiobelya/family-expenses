<?php

namespace App\Core\Application\Messenger;

interface CommandFenceContextInterface
{
    public function currentFence(): ?CommandFence;

    public function currentStateVersion(): int;

    public function observeStateVersion(int $stateVersion): void;

    public function advanceStateVersion(int $expectedVersion, int $nextVersion): void;
}
