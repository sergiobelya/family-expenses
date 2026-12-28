<?php

namespace App\Core\Application\Messenger;

interface CommandFenceValidatorInterface
{
    public function assertCurrent(CommandFence $fence): void;
}
