<?php

namespace App\Core\Application\Messenger;

interface CommandFenceMetadataKeyInterface
{
    public function keyFor(CommandFence $fence): string;
}
